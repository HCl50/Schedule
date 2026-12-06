<?php
/**
 * 课程表后端 API（PHP 7.4+）
 *
 * 单入口，通过 ?action=xxx 区分操作：
 *   GET  session        读取当前登录用户（未登录返回 null）
 *   POST register       注册并登录          { username, password }
 *   POST login          登录                { username, password }
 *   POST logout         退出登录
 *   POST changePassword 修改密码            { current, password }
 *   GET  getSchedule    读取当前用户的课程、日程与待办
 *   POST importCsv      上传 CSV 覆盖课程部分（multipart/form-data，字段名 file）
 *   POST saveSchedule   用请求体整体覆盖当前用户数据（JSON）
 *   POST addEvent       新增日程            { date: "YYYY-MM-DD", title, time? }
 *   POST deleteEvent    删除日程            { id }
 *   POST addTodo        新增提醒            { text }
 *   POST toggleTodo     勾选/取消提醒        { id, done }
 *   POST deleteTodo     删除提醒            { id }
 *   GET  getProfile     读取当前用户信息
 *   POST saveProfile    增量更新当前用户信息
 *   GET  getWallpaper   读取每日壁纸与莫奈配色（公开，尚未生成时返回 null）
 *   GET  adminOverview  管理后台概览（仅管理员）
 *
 * 数据文件：
 *   schedule.json        默认课程表模板（注册新用户时复制）
 *   user.json            默认个人设置模板（诗句库等）
 *   users.json           账号列表（含加盐 MD5 密码）
 *   data/{userId}/       每个用户独立的数据目录
 *     schedule.json      课程 / 日程 / 提醒
 *     profile.json       用户名 / 配色 / 诗句 / 显示选项
 *   wallpaper.json       必应每日壁纸与配色（由 wallpaper.php 生成）
 *
 * 密码：md5('llcjbx' . password)，盐固定为 llcjbx。
 * 默认管理员：admin / admin123，请在登录后尽快在「账户」中修改密码。
 */

declare(strict_types=1);

/** 默认课程表模板 */
const TEMPLATE_SCHEDULE_FILE = __DIR__ . '/schedule.json';
/** 默认个人设置模板 */
const TEMPLATE_PROFILE_FILE = __DIR__ . '/user.json';
/** 账号文件 */
const USERS_FILE = __DIR__ . '/users.json';
/** 用户数据目录 */
const DATA_DIR = __DIR__ . '/data';
/** 每日壁纸与配色文件 */
const WALLPAPER_FILE = __DIR__ . '/wallpaper.json';
/** 密码盐 */
const PASSWORD_SALT = 'llcjbx';
/** 默认管理员账号，仅首次创建 users.json 时写入 */
const ADMIN_USERNAME = 'admin';
const ADMIN_PASSWORD = 'admin123';
/** 上传 CSV 的大小上限（1 MB） */
const MAX_CSV_BYTES = 1048576;
/** 默认星期列 */
const DEFAULT_DAYS = ['星期一', '星期二', '星期三', '星期四', '星期五', '星期六'];
/** 允许的配色方案，需与前端 SCHEMES 的 id 一致 */
const PROFILE_THEMES = ['moss', 'indigo', 'violet', 'clay', 'celadon', 'graphite'];
/** 允许的明暗模式：始终浅色 / 始终深色 / 跟随系统 */
const PROFILE_COLOR_MODES = ['light', 'dark', 'system'];
/** 用户名默认值 */
const DEFAULT_USER_NAME = '同学';
/** 示例诗句，仅在用户清空列表或首次创建时使用 */
const DEFAULT_POEMS = [
    '人生若只如初见，何事秋风悲画扇。',
    '空山新雨后，天气晚来秋。',
    '竹影扫阶尘不动，月轮穿海水无痕。',
    '孤舟蓑笠翁，独钓寒江雪。',
    '山中何事？松花酿酒，春水煎茶。',
    '落花人独立，微雨燕双飞。',
    '醉后不知天在水，满船清梦压星河。',
    '浮云一别后，流水十年间。',
    '夜静水寒鱼不食，满船空载月明归。',
    '柴门闻犬吠，风雪夜归人。',
    '曲终人不见，江上数峰青。',
    '雨打梨花深闭门，忘了青春，误了青春。',
    '当时明月在，曾照彩云归。',
    '欲买桂花同载酒，终不似，少年游。',
    '秋风生渭水，落叶满长安。',
    '山月不知心里事，水风空落眼前花。',
    '从此音尘各悄然，春山如黛草如烟。',
    '梧桐叶上三更雨，叶叶声声是别离。',
    '何处合成愁？离人心上秋。',
    '二十四桥明月夜，玉人何处教吹箫。',
];

/** 业务异常：message 直接返回给前端，code 作为 HTTP 状态码 */
final class ApiError extends Exception
{
}

if (session_status() === PHP_SESSION_NONE) {
    session_name('schedule_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    dispatch();
} catch (ApiError $error) {
    $status = $error->getCode();
    respond(['ok' => false, 'error' => $error->getMessage()], $status >= 400 ? $status : 400);
} catch (Throwable $error) {
    error_log('[schedule api] ' . $error->getMessage());
    respond(['ok' => false, 'error' => '服务器内部错误'], 500);
}

/* =============================================================
   路由
   ============================================================= */
function dispatch(): void
{
    ensureDataDir();
    protectDataFile();
    ensureUsersFile();

    $action = isset($_GET['action']) ? (string) $_GET['action'] : '';

    switch ($action) {
        case 'session':
            requireMethod('GET');
            $user = currentUser();
            respond(['ok' => true, 'data' => $user ? safeUser($user) : null]);
            break;

        case 'register':
            requireMethod('POST');
            respond(['ok' => true, 'data' => registerUser(jsonBody())]);
            break;

        case 'login':
            requireMethod('POST');
            respond(['ok' => true, 'data' => loginUser(jsonBody())]);
            break;

        case 'logout':
            requireMethod('POST');
            respond(['ok' => true, 'data' => logoutUser()]);
            break;

        case 'changePassword':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => changePassword(jsonBody())]);
            break;

        case 'getSchedule':
            requireMethod('GET');
            requireLogin();
            respond(['ok' => true, 'data' => loadSchedule()]);
            break;

        case 'importCsv':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => importCsv()]);
            break;

        case 'saveSchedule':
            requireMethod('POST');
            requireLogin();
            $body = jsonBody();
            $payload = null;
            if (isset($body['courses']) && is_array($body['courses'])) {
                $payload = $body;
            } elseif (isset($body['data']) && is_array($body['data'])) {
                $payload = $body['data'];
            }
            if ($payload === null) {
                throw new ApiError('请求体需要包含 courses 字段', 422);
            }
            respond(['ok' => true, 'data' => saveSchedule(normalizeSchedule($payload))]);
            break;

        case 'addEvent':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => ['event' => addEvent(jsonBody())]]);
            break;

        case 'deleteEvent':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => deleteEvent(jsonBody())]);
            break;

        case 'addTodo':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => ['todo' => addTodo(jsonBody())]]);
            break;

        case 'toggleTodo':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => ['todo' => toggleTodo(jsonBody())]]);
            break;

        case 'deleteTodo':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => deleteTodo(jsonBody())]);
            break;

        case 'getProfile':
            requireMethod('GET');
            requireLogin();
            respond(['ok' => true, 'data' => loadProfile()]);
            break;

        case 'saveProfile':
            requireMethod('POST');
            requireLogin();
            respond(['ok' => true, 'data' => saveProfilePatch(jsonBody())]);
            break;

        case 'getWallpaper':
            requireMethod('GET');
            respond(['ok' => true, 'data' => loadWallpaper()]);
            break;

        case 'adminOverview':
            requireMethod('GET');
            requireAdmin();
            respond(['ok' => true, 'data' => adminOverview()]);
            break;

        default:
            throw new ApiError('未知的 action 参数', 400);
    }
}

/* =============================================================
   基础工具
   ============================================================= */

/** 输出 JSON 并结束请求 */
function respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 限定请求方法 */
function requireMethod(string $method): void
{
    $actual = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
    if ($actual !== $method) {
        throw new ApiError('请求方法不被允许', 405);
    }
}

/** 读取并解析 JSON 请求体 */
function jsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        throw new ApiError('请求体为空', 400);
    }
    $parsed = json_decode($raw, true);
    if (!is_array($parsed)) {
        throw new ApiError('请求体不是合法的 JSON 对象', 400);
    }
    return $parsed;
}

/** 生成本地唯一 ID */
function generateId(): string
{
    try {
        return bin2hex(random_bytes(8));
    } catch (Throwable $error) {
        return md5(uniqid('', true));
    }
}

/** 安全截断文本（不依赖 mbstring 扩展） */
function limitText(string $text, int $limit): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $limit, 'UTF-8');
    }
    return (string) substr($text, 0, $limit);
}

/** 校验 YYYY-MM-DD 且日期真实存在 */
function isValidDate(string $date): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matched)) {
        return false;
    }
    return checkdate((int) $matched[2], (int) $matched[3], (int) $matched[1]);
}

/** 去掉 CSV 可能带有的 BOM */
function removeBom(string $text): string
{
    return (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
}

/** 用户名归一化，用于大小写不敏感查重与登录 */
function usernameKey(string $username): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($username, 'UTF-8') : strtolower($username);
}

/** 校验用户名：2-20 位中文、字母、数字或下划线 */
function validateUsername(string $username): void
{
    if (!preg_match('/^[A-Za-z0-9_\x{4e00}-\x{9fa5}]{2,20}$/u', $username)) {
        throw new ApiError('用户名需为 2-20 位中文、字母、数字或下划线', 422);
    }
}

/** 校验密码长度 */
function validatePassword(string $password): void
{
    $length = strlen($password);
    if ($length < 6 || $length > 64) {
        throw new ApiError('密码长度需为 6-64 位', 422);
    }
}

/** 加盐 MD5（盐固定为 llcjbx） */
function hashPassword(string $password): string
{
    return md5(PASSWORD_SALT . $password);
}

function verifyPassword(string $password, string $hash): bool
{
    return hash_equals($hash, hashPassword($password));
}

/* =============================================================
   账号与登录状态
   ============================================================= */

/** 对外可见的用户字段，不包含密码 */
function safeUser(array $user): array
{
    return [
        'id' => (string) $user['id'],
        'username' => (string) $user['username'],
        'role' => (string) $user['role'],
        'createdAt' => (string) $user['createdAt'],
        'lastLoginAt' => (string) $user['lastLoginAt'],
    ];
}

/** 读取当前登录用户；未登录或账号已失效时返回 null */
function currentUser(): ?array
{
    if (empty($_SESSION['uid']) || !is_string($_SESSION['uid'])) {
        return null;
    }
    $store = loadUsersStore();
    foreach ($store['users'] as $user) {
        if ($user['id'] === $_SESSION['uid']) {
            return $user;
        }
    }
    return null;
}

function requireLogin(): array
{
    $user = currentUser();
    if ($user === null) {
        throw new ApiError('请先登录', 401);
    }
    return $user;
}

function requireAdmin(): array
{
    $user = requireLogin();
    if (($user['role'] ?? '') !== 'admin') {
        throw new ApiError('需要管理员权限', 403);
    }
    return $user;
}

/** 归一化账号文件 */
function normalizeUsersStore($data): array
{
    $users = [];
    if (is_array($data) && isset($data['users']) && is_array($data['users'])) {
        foreach ($data['users'] as $user) {
            if (!is_array($user)) {
                continue;
            }
            $id = (isset($user['id']) && is_string($user['id'])) ? trim($user['id']) : '';
            $username = (isset($user['username']) && is_string($user['username']))
                ? trim($user['username'])
                : '';
            $hash = (isset($user['passwordHash']) && is_string($user['passwordHash']))
                ? $user['passwordHash']
                : '';
            if ($id === '' || !preg_match('/^[a-f0-9]{16,32}$/', $id) || $username === '' || $hash === '') {
                continue;
            }
            $role = (isset($user['role']) && $user['role'] === 'admin') ? 'admin' : 'user';
            $users[] = [
                'id' => $id,
                'username' => $username,
                'usernameKey' => (isset($user['usernameKey']) && is_string($user['usernameKey']) && $user['usernameKey'] !== '')
                    ? $user['usernameKey']
                    : usernameKey($username),
                'passwordHash' => $hash,
                'role' => $role,
                'createdAt' => (isset($user['createdAt']) && is_string($user['createdAt']))
                    ? $user['createdAt']
                    : date('c'),
                'lastLoginAt' => (isset($user['lastLoginAt']) && is_string($user['lastLoginAt']))
                    ? $user['lastLoginAt']
                    : '',
            ];
        }
    }
    return ['version' => 1, 'users' => $users];
}

/** 共享锁读取文件，避免读到正在写入的半份 JSON */
function readFileShared(string $path)
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }
    @flock($handle, LOCK_SH);
    $raw = stream_get_contents($handle);
    @flock($handle, LOCK_UN);
    fclose($handle);
    return $raw;
}

/** 读取账号文件（不存在时自动创建默认管理员） */
function loadUsersStore(): array
{
    ensureUsersFile();
    $raw = readFileShared(USERS_FILE);
    if ($raw === false) {
        throw new ApiError('无法读取账号文件，请检查目录写入权限', 500);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new ApiError('账号文件不是合法的 JSON，请检查 users.json', 500);
    }
    return normalizeUsersStore($decoded);
}

/** 首次运行时创建账号文件与默认管理员 */
function ensureUsersFile(): void
{
    ensureDataDir();

    if (is_file(USERS_FILE)) {
        $raw = readFileShared(USERS_FILE);
        $decoded = ($raw === false) ? null : json_decode($raw, true);
        $store = normalizeUsersStore($decoded);
        if ($store['users'] !== []) {
            return;
        }
    }

    $admin = [
        'id' => generateId(),
        'username' => ADMIN_USERNAME,
        'usernameKey' => usernameKey(ADMIN_USERNAME),
        'passwordHash' => hashPassword(ADMIN_PASSWORD),
        'role' => 'admin',
        'createdAt' => date('c'),
        'lastLoginAt' => '',
    ];
    writeJsonAtomic(USERS_FILE, ['version' => 1, 'users' => [$admin]]);
    ensureUserDataFiles($admin);
}

/**
 * 加锁读改写账号文件
 * @return array{store: array, result: mixed}
 */
function mutateUsers(callable $mutator): array
{
    ensureUsersFile();

    $handle = @fopen(USERS_FILE, 'c+');
    if ($handle === false) {
        throw new ApiError('无法打开账号文件，请检查目录写入权限', 500);
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new ApiError('无法锁定账号文件', 500);
    }

    try {
        $raw = stream_get_contents($handle);
        $decoded = ($raw === false || trim($raw) === '') ? null : json_decode($raw, true);
        $store = normalizeUsersStore($decoded);
        $result = $mutator($store);

        $json = json_encode(
            $store,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        if ($json === false) {
            throw new ApiError('账号数据编码失败', 500);
        }

        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, $json) === false) {
            throw new ApiError('写入账号文件失败，请检查目录写入权限', 500);
        }
        fflush($handle);

        return ['store' => $store, 'result' => $result];
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** 注册新用户并写入默认课程与个人设置 */
function registerUser(array $body): array
{
    $username = isset($body['username']) ? trim((string) $body['username']) : '';
    $password = isset($body['password']) ? (string) $body['password'] : '';

    validateUsername($username);
    validatePassword($password);

    $user = [
        'id' => generateId(),
        'username' => $username,
        'usernameKey' => usernameKey($username),
        'passwordHash' => hashPassword($password),
        'role' => 'user',
        'createdAt' => date('c'),
        'lastLoginAt' => date('c'),
    ];

    // 先创建用户数据目录；若用户名冲突再清理
    ensureUserDataFiles($user);

    try {
        $outcome = mutateUsers(function (array &$store) use ($user): array {
            foreach ($store['users'] as $existing) {
                if ($existing['usernameKey'] === $user['usernameKey']) {
                    throw new ApiError('该用户名已被注册', 409);
                }
            }
            $store['users'][] = $user;
            return $user;
        });
        $user = $outcome['result'];
    } catch (Throwable $error) {
        removeUserDataDir($user['id']);
        throw $error;
    }

    session_regenerate_id(true);
    $_SESSION['uid'] = $user['id'];
    return safeUser($user);
}

/** 登录并更新最近登录时间 */
function loginUser(array $body): array
{
    $username = isset($body['username']) ? trim((string) $body['username']) : '';
    $password = isset($body['password']) ? (string) $body['password'] : '';
    $key = usernameKey($username);

    $store = loadUsersStore();
    $matched = null;
    foreach ($store['users'] as $user) {
        if ($user['usernameKey'] === $key) {
            $matched = $user;
            break;
        }
    }
    if ($matched === null || !verifyPassword($password, $matched['passwordHash'])) {
        throw new ApiError('用户名或密码错误', 401);
    }

    $outcome = mutateUsers(function (array &$store) use ($matched): array {
        foreach ($store['users'] as $index => $user) {
            if ($user['id'] === $matched['id']) {
                $store['users'][$index]['lastLoginAt'] = date('c');
                return $store['users'][$index];
            }
        }
        throw new ApiError('账号不存在', 401);
    });

    $user = $outcome['result'];
    ensureUserDataFiles($user);
    session_regenerate_id(true);
    $_SESSION['uid'] = $user['id'];
    return safeUser($user);
}

/** 退出登录 */
function logoutUser(): array
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
    return ['loggedOut' => true];
}

/** 修改当前用户密码 */
function changePassword(array $body): array
{
    $user = requireLogin();
    $current = isset($body['current']) ? (string) $body['current'] : '';
    $password = isset($body['password']) ? (string) $body['password'] : '';

    validatePassword($password);
    if (!verifyPassword($current, $user['passwordHash'])) {
        throw new ApiError('当前密码不正确', 422);
    }

    mutateUsers(function (array &$store) use ($user, $password): bool {
        foreach ($store['users'] as $index => $item) {
            if ($item['id'] === $user['id']) {
                $store['users'][$index]['passwordHash'] = hashPassword($password);
                return true;
            }
        }
        throw new ApiError('账号不存在', 401);
    });

    session_regenerate_id(true);
    return ['changed' => true];
}

/* =============================================================
   用户数据文件
   ============================================================= */

/** 数据目录与访问保护 */
function ensureDataDir(): void
{
    if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0755, true) && !is_dir(DATA_DIR)) {
        throw new ApiError('无法创建用户数据目录', 500);
    }
    $htaccess = DATA_DIR . '/.htaccess';
    if (!is_file($htaccess)) {
        $rules = "<IfModule mod_authz_core.c>\n"
            . "  Require all denied\n"
            . "</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n"
            . "  Order allow,deny\n"
            . "  Deny from all\n"
            . "</IfModule>\n";
        @file_put_contents($htaccess, $rules, LOCK_EX);
    }
}

/** 通过 .htaccess 拒绝 Apache 直接访问数据文件（Nginx 需在站点配置中处理） */
function protectDataFile(): void
{
    $htaccess = __DIR__ . '/.htaccess';
    $marker = '# schedule-data-protection';
    $existing = @file_get_contents($htaccess);
    if ($existing !== false && strpos($existing, $marker) !== false) {
        return;
    }
    $rules = $marker . "\n"
        . '<FilesMatch "^(schedule|user|users|wallpaper)\.json$">' . "\n"
        . "  <IfModule mod_authz_core.c>\n"
        . "    Require all denied\n"
        . "  </IfModule>\n"
        . "  <IfModule !mod_authz_core.c>\n"
        . "    Order allow,deny\n"
        . "    Deny from all\n"
        . "  </IfModule>\n"
        . "</FilesMatch>\n";
    if ($existing !== false && trim($existing) !== '') {
        $rules = rtrim($existing) . "\n\n" . $rules;
    }
    @file_put_contents($htaccess, $rules, LOCK_EX);
}

/** 用户数据目录 */
function userDataDir(array $user): string
{
    $id = isset($user['id']) ? (string) $user['id'] : '';
    if (!preg_match('/^[a-f0-9]{16,32}$/', $id)) {
        throw new ApiError('用户 ID 不合法', 500);
    }
    return DATA_DIR . '/' . $id;
}

function userScheduleFile(array $user): string
{
    return userDataDir($user) . '/schedule.json';
}

function userProfileFile(array $user): string
{
    return userDataDir($user) . '/profile.json';
}

/** 创建当前用户的数据文件（不存在时从模板生成） */
function ensureUserDataFiles(array $user): void
{
    $dir = userDataDir($user);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new ApiError('无法创建用户数据目录', 500);
    }

    $scheduleFile = userScheduleFile($user);
    if (!is_file($scheduleFile)) {
        writeJsonAtomic($scheduleFile, defaultUserSchedule());
    }

    $profileFile = userProfileFile($user);
    if (!is_file($profileFile)) {
        writeJsonAtomic($profileFile, defaultProfileFor($user['username']));
    }
}

/** 删除用户数据目录（注册失败回滚用） */
function removeUserDataDir(string $id): void
{
    if (!preg_match('/^[a-f0-9]{16,32}$/', $id)) {
        return;
    }
    $dir = DATA_DIR . '/' . $id;
    @unlink($dir . '/schedule.json');
    @unlink($dir . '/profile.json');
    @rmdir($dir);
}

/** 新用户的默认课程数据：复制当前 schedule.json 的课程部分 */
function defaultUserSchedule(): array
{
    $source = null;
    if (is_file(TEMPLATE_SCHEDULE_FILE)) {
        $raw = @file_get_contents(TEMPLATE_SCHEDULE_FILE);
        $decoded = ($raw === false) ? null : json_decode($raw, true);
        if (is_array($decoded)) {
            $source = $decoded;
        }
    }
    if ($source === null) {
        $source = defaultSchedule();
    }

    $data = normalizeSchedule($source);
    $data['events'] = [];
    $data['todos'] = [];
    $data['meta'] = [
        'version' => 1,
        'createdAt' => date('c'),
        'updatedAt' => date('c'),
    ];
    return $data;
}

/** 新用户的默认个人设置：必应壁纸主题 + 模板中的诗句库 */
function defaultProfileFor(string $username): array
{
    $source = [];
    if (is_file(TEMPLATE_PROFILE_FILE)) {
        $raw = @file_get_contents(TEMPLATE_PROFILE_FILE);
        $decoded = ($raw === false) ? null : json_decode($raw, true);
        if (is_array($decoded)) {
            $source = $decoded;
        }
    }

    $profile = normalizeProfile($source);
    $profile['name'] = limitText($username, 20);
    $profile['wallpaper'] = true; // 必应壁纸作为默认主题
    $profile['poem'] = ['date' => '', 'text' => ''];
    $profile['updatedAt'] = date('c');
    return $profile;
}

/** 读取当前用户的课程数据（保证文件存在且可解析） */
function loadSchedule(): array
{
    $user = requireLogin();
    ensureUserDataFiles($user);

    $raw = readFileShared(userScheduleFile($user));
    if ($raw === false) {
        throw new ApiError('无法读取数据文件，请检查目录写入权限', 500);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ApiError('数据文件不是合法的 JSON', 500);
    }
    return normalizeSchedule($data);
}

/** 原子写入（先写临时文件再改名） */
function writeJsonAtomic(string $path, array $data): void
{
    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    if ($json === false) {
        throw new ApiError('数据编码失败，请检查数据内容', 500);
    }

    $tempFile = $path . '.tmp';
    if (@file_put_contents($tempFile, $json, LOCK_EX) === false) {
        throw new ApiError('写入数据文件失败，请检查目录写入权限', 500);
    }

    if (!@rename($tempFile, $path)) {
        @unlink($tempFile);
        if (@file_put_contents($path, $json, LOCK_EX) === false) {
            throw new ApiError('写入数据文件失败，请检查目录写入权限', 500);
        }
    }
}

/**
 * 加锁读改写当前用户的课程数据
 * @param callable $mutator 接收归一化数据（引用传递），返回本次操作结果
 * @return array{data: array, result: mixed}
 */
function mutateSchedule(callable $mutator): array
{
    $user = requireLogin();
    ensureUserDataFiles($user);
    $file = userScheduleFile($user);

    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        throw new ApiError('无法打开数据文件，请检查目录写入权限', 500);
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new ApiError('无法锁定数据文件', 500);
    }

    try {
        $raw = stream_get_contents($handle);
        $decoded = ($raw === false || trim($raw) === '') ? null : json_decode($raw, true);
        if ($decoded !== null && !is_array($decoded)) {
            throw new ApiError('数据文件不是合法的 JSON', 500);
        }

        $data = normalizeSchedule(is_array($decoded) ? $decoded : defaultUserSchedule());
        $result = $mutator($data);
        $data['meta']['updatedAt'] = date('c');

        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        if ($json === false) {
            throw new ApiError('数据编码失败，请检查数据内容', 500);
        }

        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, $json) === false) {
            throw new ApiError('写入数据文件失败，请检查目录写入权限', 500);
        }
        fflush($handle);

        return ['data' => $data, 'result' => $result];
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** 整体覆盖保存当前用户数据 */
function saveSchedule(array $data): array
{
    $user = requireLogin();
    ensureUserDataFiles($user);
    $data['meta']['updatedAt'] = date('c');
    writeJsonAtomic(userScheduleFile($user), $data);
    return $data;
}

/* =============================================================
   数据结构
   ============================================================= */

/** 默认课程表（模板缺失时的兜底） */
function defaultSchedule(): array
{
    $days = DEFAULT_DAYS;
    $sourceRows = [
        ['8:00~8:45',   ['语文', '生物', '英语', '物理', '英语', '语文']],
        ['8:55~9:40',   ['物理', '数学', '化学', '语文', '体育', '生物']],
        ['10:10~11:00', ['生物', '英语', '数学', '英语', '数学', '物理']],
        ['11:10~11:55', ['英语', '化学', '语文', '数学', '语文', '化学']],
        ['14:00~14:45', ['数学', '语文', '物理', '化学', '生物', '英语']],
        ['15:00~15:45', ['英语', '物理', '生物', '生物', '化学', '数学']],
        ['15:55~16:40', ['化学', '体育', '语文', '数学', '物理', '学科测试']],
        ['16:50~17:35', ['班会', '静修课', '体锻', '学科拓展/音乐', '静修课', '学科测试']],
    ];

    $rows = [];
    foreach ($sourceRows as $sourceRow) {
        $time = (string) $sourceRow[0];
        $subjects = $sourceRow[1];
        $cells = [];
        foreach ($days as $index => $day) {
            $cells[$day] = isset($subjects[$index]) ? $subjects[$index] : '';
        }
        $rows[] = ['time' => $time, 'cells' => $cells];
    }

    $eveningTeachers = [
        '星期一' => '何杨',
        '星期二' => '吴错',
        '星期三' => '王妙芳',
        '星期四' => '何杨',
    ];
    $eveningRows = [
        ['18:30~19:40', '第一节'],
        ['19:50~21:00', '第二节'],
    ];
    foreach ($eveningRows as $eveningRow) {
        $cells = [];
        foreach ($days as $day) {
            $cells[$day] = isset($eveningTeachers[$day])
                ? [
                    'subject' => '晚自习',
                    'teacher' => $eveningTeachers[$day],
                    'note' => $eveningRow[1] . '晚自习',
                ]
                : '';
        }
        $rows[] = ['time' => $eveningRow[0], 'cells' => $cells];
    }

    return [
        'courses' => ['days' => $days, 'rows' => $rows],
        'events' => [],
        'todos' => [],
        'meta' => [
            'version' => 1,
            'createdAt' => date('c'),
            'updatedAt' => date('c'),
        ],
    ];
}

/** 归一化整份数据：保留自定义字段，同时保证核心结构可用 */
function normalizeSchedule(array $data): array
{
    $courses = (isset($data['courses']) && is_array($data['courses'])) ? $data['courses'] : [];

    $days = [];
    if (isset($courses['days']) && is_array($courses['days'])) {
        foreach ($courses['days'] as $day) {
            if (is_string($day) && trim($day) !== '') {
                $days[] = trim($day);
            }
        }
    }
    if ($days === []) {
        $days = DEFAULT_DAYS;
    }

    $rows = [];
    if (isset($courses['rows']) && is_array($courses['rows'])) {
        foreach ($courses['rows'] as $row) {
            if (!is_array($row) || !isset($row['time']) || !is_string($row['time'])) {
                continue;
            }
            $time = trim($row['time']);
            if ($time === '') {
                continue;
            }

            $rawCells = (isset($row['cells']) && is_array($row['cells'])) ? $row['cells'] : [];
            $cells = [];
            foreach ($days as $day) {
                $value = isset($rawCells[$day]) ? $rawCells[$day] : '';
                $cells[$day] = (is_string($value) || is_array($value)) ? $value : '';
            }

            $normalizedRow = $row;
            $normalizedRow['time'] = $time;
            $normalizedRow['cells'] = $cells;
            $rows[] = $normalizedRow;
        }
    }

    $data['courses'] = array_merge($courses, ['days' => $days, 'rows' => $rows]);
    $data['events'] = normalizeEvents(isset($data['events']) ? $data['events'] : []);
    $data['todos'] = normalizeTodos(isset($data['todos']) ? $data['todos'] : []);

    $meta = (isset($data['meta']) && is_array($data['meta'])) ? $data['meta'] : [];
    if (!isset($meta['updatedAt'])) {
        $meta['updatedAt'] = date('c');
    }
    $data['meta'] = $meta;

    return $data;
}

/** 归一化日程数组 */
function normalizeEvents($events): array
{
    if (!is_array($events)) {
        return [];
    }

    $result = [];
    foreach ($events as $event) {
        if (!is_array($event)) {
            continue;
        }
        $date = (isset($event['date']) && is_string($event['date'])) ? trim($event['date']) : '';
        $title = (isset($event['title']) && is_string($event['title'])) ? trim($event['title']) : '';
        if (!isValidDate($date) || $title === '') {
            continue;
        }

        $time = (isset($event['time']) && is_string($event['time'])) ? trim($event['time']) : '';
        if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            $time = '';
        }

        $event['id'] = (isset($event['id']) && is_string($event['id']) && $event['id'] !== '')
            ? $event['id']
            : generateId();
        $event['date'] = $date;
        $event['title'] = limitText($title, 120);
        $event['time'] = $time;
        $result[] = $event;
    }
    return $result;
}

/** 归一化提醒数组 */
function normalizeTodos($todos): array
{
    if (!is_array($todos)) {
        return [];
    }

    $result = [];
    foreach ($todos as $todo) {
        if (!is_array($todo)) {
            continue;
        }
        $text = (isset($todo['text']) && is_string($todo['text'])) ? trim($todo['text']) : '';
        if ($text === '') {
            continue;
        }

        $todo['id'] = (isset($todo['id']) && is_string($todo['id']) && $todo['id'] !== '')
            ? $todo['id']
            : generateId();
        $todo['text'] = limitText($text, 200);
        $todo['done'] = isset($todo['done']) ? (bool) $todo['done'] : false;
        $result[] = $todo;
    }
    return $result;
}

/* =============================================================
   日程与提醒
   ============================================================= */
function addEvent(array $body): array
{
    $date = isset($body['date']) ? trim((string) $body['date']) : '';
    $title = isset($body['title']) ? trim((string) $body['title']) : '';
    $time = isset($body['time']) ? trim((string) $body['time']) : '';

    if (!isValidDate($date)) {
        throw new ApiError('日期格式应为 YYYY-MM-DD', 422);
    }
    if ($title === '') {
        throw new ApiError('日程内容不能为空', 422);
    }
    if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        throw new ApiError('时间格式应为 HH:MM', 422);
    }

    $event = [
        'id' => generateId(),
        'date' => $date,
        'title' => limitText($title, 120),
        'time' => $time,
        'createdAt' => date('c'),
    ];

    $outcome = mutateSchedule(function (array &$data) use ($event): array {
        $data['events'][] = $event;
        return $event;
    });

    return $outcome['result'];
}

function deleteEvent(array $body): array
{
    $id = isset($body['id']) ? trim((string) $body['id']) : '';
    if ($id === '') {
        throw new ApiError('缺少日程 id', 422);
    }

    $outcome = mutateSchedule(function (array &$data) use ($id): string {
        $remaining = [];
        $found = false;
        foreach ($data['events'] as $event) {
            if (isset($event['id']) && $event['id'] === $id) {
                $found = true;
                continue;
            }
            $remaining[] = $event;
        }
        if (!$found) {
            throw new ApiError('未找到该日程', 404);
        }
        $data['events'] = $remaining;
        return $id;
    });

    return ['deleted' => $outcome['result']];
}

function addTodo(array $body): array
{
    $text = isset($body['text']) ? trim((string) $body['text']) : '';
    if ($text === '') {
        throw new ApiError('提醒内容不能为空', 422);
    }

    $todo = [
        'id' => generateId(),
        'text' => limitText($text, 200),
        'done' => false,
        'createdAt' => date('c'),
    ];

    $outcome = mutateSchedule(function (array &$data) use ($todo): array {
        $data['todos'][] = $todo;
        return $todo;
    });

    return $outcome['result'];
}

function toggleTodo(array $body): array
{
    $id = isset($body['id']) ? trim((string) $body['id']) : '';
    $done = isset($body['done']) ? (bool) $body['done'] : true;
    if ($id === '') {
        throw new ApiError('缺少提醒 id', 422);
    }

    $outcome = mutateSchedule(function (array &$data) use ($id, $done): array {
        foreach ($data['todos'] as $index => $todo) {
            if (isset($todo['id']) && $todo['id'] === $id) {
                $data['todos'][$index]['done'] = $done;
                return $data['todos'][$index];
            }
        }
        throw new ApiError('未找到该提醒', 404);
    });

    return $outcome['result'];
}

function deleteTodo(array $body): array
{
    $id = isset($body['id']) ? trim((string) $body['id']) : '';
    if ($id === '') {
        throw new ApiError('缺少提醒 id', 422);
    }

    $outcome = mutateSchedule(function (array &$data) use ($id): string {
        $remaining = [];
        $found = false;
        foreach ($data['todos'] as $todo) {
            if (isset($todo['id']) && $todo['id'] === $id) {
                $found = true;
                continue;
            }
            $remaining[] = $todo;
        }
        if (!$found) {
            throw new ApiError('未找到该提醒', 404);
        }
        $data['todos'] = $remaining;
        return $id;
    });

    return ['deleted' => $outcome['result']];
}

/* =============================================================
   CSV 导入
   ============================================================= */

/**
 * 解析上传的 CSV 并覆盖当前用户的课程部分
 */
function importCsv(): array
{
    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        throw new ApiError('请选择要导入的 CSV 文件', 400);
    }

    $file = $_FILES['file'];
    $errorCode = isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new ApiError(csvUploadError($errorCode), 400);
    }

    $size = isset($file['size']) ? (int) $file['size'] : 0;
    if ($size <= 0) {
        throw new ApiError('CSV 文件为空', 422);
    }
    if ($size > MAX_CSV_BYTES) {
        throw new ApiError('CSV 文件不能超过 1 MB', 413);
    }

    $tempPath = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
    if ($tempPath === '' || !is_uploaded_file($tempPath)) {
        throw new ApiError('上传文件无效', 400);
    }

    $handle = @fopen($tempPath, 'rb');
    if ($handle === false) {
        throw new ApiError('无法读取上传的 CSV 文件', 500);
    }

    $header = fgetcsv($handle, 0, ',', '"', '');
    if (!is_array($header) || count($header) < 2) {
        fclose($handle);
        throw new ApiError('CSV 至少需要一列时间与一列星期', 422);
    }

    $days = [];
    foreach (array_slice($header, 1) as $rawDay) {
        $day = trim(removeBom((string) $rawDay));
        if ($day !== '') {
            $days[] = limitText($day, 20);
        }
    }
    if ($days === []) {
        fclose($handle);
        throw new ApiError('CSV 缺少星期列', 422);
    }

    $rows = [];
    while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        if (!is_array($line) || count($line) < 2) {
            continue;
        }
        $time = trim(removeBom((string) $line[0]));
        if ($time === '') {
            continue;
        }

        $cells = [];
        foreach ($days as $index => $day) {
            $cells[$day] = isset($line[$index + 1]) ? trim((string) $line[$index + 1]) : '';
        }
        $rows[] = ['time' => limitText($time, 24), 'cells' => $cells];
    }
    fclose($handle);

    if ($rows === []) {
        throw new ApiError('CSV 中没有有效的课程行', 422);
    }

    $outcome = mutateSchedule(function (array &$data) use ($days, $rows): array {
        $data['courses'] = array_merge($data['courses'], [
            'days' => $days,
            'rows' => $rows,
        ]);
        return ['rows' => count($rows)];
    });

    return $outcome['data'];
}

/** 上传错误码 → 可读文案 */
function csvUploadError(int $code): string
{
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'CSV 文件超过服务器允许的大小';
        case UPLOAD_ERR_PARTIAL:
            return 'CSV 文件上传不完整，请重试';
        case UPLOAD_ERR_NO_FILE:
            return '请选择要导入的 CSV 文件';
        case UPLOAD_ERR_NO_TMP_DIR:
            return '服务器缺少临时目录，无法完成上传';
        case UPLOAD_ERR_CANT_WRITE:
            return '服务器无法写入上传文件';
        case UPLOAD_ERR_EXTENSION:
            return '上传被服务器扩展中断';
        default:
            return 'CSV 上传失败';
    }
}

/* =============================================================
   用户信息（用户名 / 配色 / 诗句 / 显示选项）
   ============================================================= */

/** 默认用户信息 */
function defaultProfile(): array
{
    return [
        'name' => DEFAULT_USER_NAME,
        'theme' => 'moss',
        'colorMode' => 'system',
        'wallpaper' => false,
        'showSeconds' => false,
        'poem' => ['date' => '', 'text' => ''],
        'poems' => DEFAULT_POEMS,
        'updatedAt' => date('c'),
    ];
}

/** 归一化用户信息，保证字段可用 */
function normalizeProfile(array $data): array
{
    $name = (isset($data['name']) && is_string($data['name'])) ? trim($data['name']) : '';
    if ($name === '') {
        $name = DEFAULT_USER_NAME;
    }

    $theme = (isset($data['theme']) && is_string($data['theme'])) ? $data['theme'] : 'moss';
    if (!in_array($theme, PROFILE_THEMES, true)) {
        $theme = 'moss';
    }

    $colorMode = (isset($data['colorMode']) && is_string($data['colorMode'])) ? $data['colorMode'] : 'system';
    if (!in_array($colorMode, PROFILE_COLOR_MODES, true)) {
        $colorMode = 'system';
    }

    $poems = [];
    if (isset($data['poems']) && is_array($data['poems'])) {
        foreach ($data['poems'] as $line) {
            if (is_string($line) && trim($line) !== '') {
                $poems[] = limitText(trim($line), 120);
            }
        }
    }
    if ($poems === []) {
        $poems = DEFAULT_POEMS;
    }

    $poem = ['date' => '', 'text' => ''];
    if (isset($data['poem']) && is_array($data['poem'])) {
        $date = (isset($data['poem']['date']) && is_string($data['poem']['date']))
            ? trim($data['poem']['date'])
            : '';
        $text = (isset($data['poem']['text']) && is_string($data['poem']['text']))
            ? trim($data['poem']['text'])
            : '';
        if (isValidDate($date) && $text !== '') {
            $poem = ['date' => $date, 'text' => limitText($text, 120)];
        }
    }

    return [
        'name' => limitText($name, 20),
        'theme' => $theme,
        'colorMode' => $colorMode,
        'wallpaper' => isset($data['wallpaper']) ? (bool) $data['wallpaper'] : false,
        'showSeconds' => isset($data['showSeconds']) ? (bool) $data['showSeconds'] : false,
        'poem' => $poem,
        'poems' => $poems,
        'updatedAt' => (isset($data['updatedAt']) && is_string($data['updatedAt']))
            ? $data['updatedAt']
            : date('c'),
    ];
}

/** 读取当前用户的个人设置 */
function loadProfile(): array
{
    $user = requireLogin();
    ensureUserDataFiles($user);
    $file = userProfileFile($user);

    $raw = readFileShared($file);
    if ($raw === false) {
        throw new ApiError('无法读取用户数据文件，请检查目录写入权限', 500);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ApiError('用户数据文件不是合法的 JSON', 500);
    }
    return normalizeProfile($data);
}

/** 增量更新当前用户的个人设置 */
function saveProfilePatch(array $patch): array
{
    $user = requireLogin();
    $profile = loadProfile();

    if (array_key_exists('name', $patch)) {
        $name = is_string($patch['name']) ? trim($patch['name']) : '';
        if ($name === '') {
            throw new ApiError('用户名不能为空', 422);
        }
        $profile['name'] = limitText($name, 20);
    }

    if (array_key_exists('theme', $patch)) {
        $theme = is_string($patch['theme']) ? $patch['theme'] : '';
        if (!in_array($theme, PROFILE_THEMES, true)) {
            throw new ApiError('未知的配色方案', 422);
        }
        $profile['theme'] = $theme;
    }

    if (array_key_exists('colorMode', $patch)) {
        $colorMode = is_string($patch['colorMode']) ? $patch['colorMode'] : '';
        if (!in_array($colorMode, PROFILE_COLOR_MODES, true)) {
            throw new ApiError('未知的明暗模式', 422);
        }
        $profile['colorMode'] = $colorMode;
    }

    if (array_key_exists('wallpaper', $patch)) {
        $profile['wallpaper'] = (bool) $patch['wallpaper'];
    }

    if (array_key_exists('showSeconds', $patch)) {
        $profile['showSeconds'] = (bool) $patch['showSeconds'];
    }

    if (array_key_exists('poems', $patch)) {
        $lines = [];
        if (is_array($patch['poems'])) {
            foreach ($patch['poems'] as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $lines[] = limitText(trim($line), 120);
                }
            }
        }
        if ($lines === []) {
            throw new ApiError('诗句列表不能为空', 422);
        }
        $profile['poems'] = array_slice($lines, 0, 300);
        if (!in_array($profile['poem']['text'], $profile['poems'], true)) {
            $profile['poem'] = ['date' => '', 'text' => ''];
        }
    }

    if (array_key_exists('poem', $patch)) {
        $poem = is_array($patch['poem']) ? $patch['poem'] : [];
        $date = (isset($poem['date']) && is_string($poem['date'])) ? trim($poem['date']) : '';
        $text = (isset($poem['text']) && is_string($poem['text'])) ? trim($poem['text']) : '';
        if (!isValidDate($date) || $text === '') {
            throw new ApiError('诗句记录格式不正确', 422);
        }
        $profile['poem'] = ['date' => $date, 'text' => limitText($text, 120)];
    }

    $profile['updatedAt'] = date('c');
    writeJsonAtomic(userProfileFile($user), $profile);
    return $profile;
}

/* =============================================================
   每日壁纸
   ============================================================= */

/**
 * 读取 wallpaper.php 生成的每日壁纸数据
 * 文件不存在或内容不可用时返回 null，前端会回退到普通主题
 */
function loadWallpaper(): ?array
{
    if (!is_file(WALLPAPER_FILE)) {
        return null;
    }

    $raw = @file_get_contents(WALLPAPER_FILE);
    if ($raw === false || trim($raw) === '') {
        return null;
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }

    $url = (isset($data['url']) && is_string($data['url'])) ? trim($data['url']) : '';
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if ($url === '' || !in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    return [
        'version' => 1,
        'date' => (isset($data['date']) && is_string($data['date'])) ? trim($data['date']) : '',
        'url' => $url,
        'title' => (isset($data['title']) && is_string($data['title'])) ? trim($data['title']) : '',
        'copyright' => (isset($data['copyright']) && is_string($data['copyright']))
            ? trim($data['copyright'])
            : '',
        'colors' => normalizeWallpaperColors(isset($data['colors']) ? $data['colors'] : []),
        'updatedAt' => (isset($data['updatedAt']) && is_string($data['updatedAt']))
            ? $data['updatedAt']
            : '',
    ];
}

/** 只保留合法的 #RRGGBB 颜色，避免把异常内容写进样式 */
function normalizeWallpaperColors($colors): array
{
    $keys = ['primary', 'primaryHover', 'onPrimary', 'primaryContainer', 'onPrimaryContainer'];
    $modes = ['light', 'dark'];
    $result = ['light' => [], 'dark' => []];

    if (!is_array($colors)) {
        return $result;
    }

    foreach ($modes as $mode) {
        $source = (isset($colors[$mode]) && is_array($colors[$mode])) ? $colors[$mode] : [];
        foreach ($keys as $key) {
            $value = (isset($source[$key]) && is_string($source[$key])) ? trim($source[$key]) : '';
            if (preg_match('/^#[0-9A-Fa-f]{6}$/', $value)) {
                $result[$mode][$key] = $value;
            }
        }
    }

    return $result;
}

/* =============================================================
   管理后台
   ============================================================= */

/** 单个用户的数据摘要 */
function buildUserSummary(array $user): array
{
    $schedule = null;
    $profile = null;
    $bytes = 0;

    $scheduleFile = userScheduleFile($user);
    if (is_file($scheduleFile)) {
        $bytes += (int) @filesize($scheduleFile);
        $raw = readFileShared($scheduleFile);
        $decoded = ($raw === false) ? null : json_decode($raw, true);
        if (is_array($decoded)) {
            $schedule = normalizeSchedule($decoded);
        }
    }

    $profileFile = userProfileFile($user);
    if (is_file($profileFile)) {
        $bytes += (int) @filesize($profileFile);
        $raw = readFileShared($profileFile);
        $decoded = ($raw === false) ? null : json_decode($raw, true);
        if (is_array($decoded)) {
            $profile = normalizeProfile($decoded);
        }
    }

    $courses = ($schedule !== null && isset($schedule['courses']['rows']) && is_array($schedule['courses']['rows']))
        ? count($schedule['courses']['rows'])
        : 0;
    $days = ($schedule !== null && isset($schedule['courses']['days']) && is_array($schedule['courses']['days']))
        ? count($schedule['courses']['days'])
        : 0;
    $events = ($schedule !== null && isset($schedule['events'])) ? count($schedule['events']) : 0;
    $todos = ($schedule !== null && isset($schedule['todos'])) ? count($schedule['todos']) : 0;
    $doneTodos = 0;
    if ($schedule !== null) {
        foreach ($schedule['todos'] as $todo) {
            if (!empty($todo['done'])) {
                $doneTodos += 1;
            }
        }
    }

    return [
        'id' => (string) $user['id'],
        'username' => (string) $user['username'],
        'role' => (string) $user['role'],
        'name' => $profile !== null ? $profile['name'] : '',
        'theme' => $profile !== null ? $profile['theme'] : '',
        'colorMode' => $profile !== null ? $profile['colorMode'] : '',
        'wallpaper' => $profile !== null ? (bool) $profile['wallpaper'] : false,
        'showSeconds' => $profile !== null ? (bool) $profile['showSeconds'] : false,
        'days' => $days,
        'courses' => $courses,
        'events' => $events,
        'todos' => $todos,
        'doneTodos' => $doneTodos,
        'dataBytes' => $bytes,
        'createdAt' => (string) $user['createdAt'],
        'lastLoginAt' => (string) $user['lastLoginAt'],
    ];
}

/** 管理后台数据概览 */
function adminOverview(): array
{
    $store = loadUsersStore();
    $users = [];
    $stats = [
        'totalUsers' => 0,
        'adminUsers' => 0,
        'wallpaperUsers' => 0,
        'totalCourses' => 0,
        'totalEvents' => 0,
        'totalTodos' => 0,
        'doneTodos' => 0,
        'dataBytes' => 0,
        'lastLoginAt' => '',
    ];

    foreach ($store['users'] as $user) {
        $summary = buildUserSummary($user);
        $users[] = $summary;
        $stats['totalUsers'] += 1;
        if ($summary['role'] === 'admin') {
            $stats['adminUsers'] += 1;
        }
        if ($summary['wallpaper']) {
            $stats['wallpaperUsers'] += 1;
        }
        $stats['totalCourses'] += $summary['courses'];
        $stats['totalEvents'] += $summary['events'];
        $stats['totalTodos'] += $summary['todos'];
        $stats['doneTodos'] += $summary['doneTodos'];
        $stats['dataBytes'] += $summary['dataBytes'];
        if ($summary['lastLoginAt'] > $stats['lastLoginAt']) {
            $stats['lastLoginAt'] = $summary['lastLoginAt'];
        }
    }

    $stats['dataBytes'] += (int) @filesize(USERS_FILE);

    usort($users, function (array $a, array $b): int {
        return strcmp($b['createdAt'], $a['createdAt']);
    });

    $wallpaper = loadWallpaper();

    return [
        'stats' => $stats,
        'users' => $users,
        'wallpaper' => $wallpaper === null ? null : [
            'date' => $wallpaper['date'],
            'url' => $wallpaper['url'],
            'title' => $wallpaper['title'],
            'copyright' => $wallpaper['copyright'],
            'updatedAt' => $wallpaper['updatedAt'],
        ],
        'generatedAt' => date('c'),
    ];
}
