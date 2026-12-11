# 📚 Schedule
当前版本：V1.0.7

一个轻量的个人信息聚合平台：**原生前端 + PHP 单入口 API**，无需框架、无需数据库。
支持注册登录，每个账号的课程、日程、待办与偏好独立存放在服务端 JSON 中，互不干扰；新账号会自动复制当前课程表作为默认课程安排。

界面遵循 Material You 的克制风格，动画统一使用非线性缓动，桌面与手机分别采用表格 / 卡片布局。

---

## ✨ 功能一览

- **账号系统**：注册 / 登录 / 退出，每个账号拥有独立的课程、日程、待办、诗句与外观偏好；新账号自动复制当前课程表作为默认课程
- **账户安全**：密码使用加盐 MD5（盐为 `llcjbx`）存储，可在设置「账户与安全」中修改密码
- **Apple 通行密钥**：在设置「账户与安全」中添加通行密钥后，可在登录页使用 Apple 通行密钥免密登录（WebAuthn，需要 HTTPS 或 localhost；每个账号一个）
- **管理后台**：管理员可查看数据概览、今日壁纸与全部用户列表
- **实时课程状态**：上课中 / 课间 / 课前 / 已结束，剩余分钟数逐秒滚动更新，并预告下一节课
- **完整周课程表**：桌面端表格、移动端按天卡片，点击任意课程查看备注与值班老师
- **晚自习**：支持标注值班老师
- **节次预览**：点击尚未开始的节次，面板显示「距开课」倒计时与空进度条，「回到当前」按钮渐显；到点或点击按钮即渐隐退出
- **进度可视化**：当前课程主进度条 + 每节轨道底部细进度条，一切变化均带非线性过渡
- **待办事项**：新增、勾选、删除（删除前弹窗确认），空状态在列表区域水平垂直居中；大屏设备上待办卡片与主状态卡片并列，待办居左、主状态居右
- **今日一签**：位于日历卡片右侧下方，每个账号每天可长按按钮抽签一次，签文为鸿运 / 大吉 / 吉 / 小吉 / 顺 / 平，概率依次递减；长按时按钮轻微抖动，结果从中心缩放弹出，抽签后按钮隐藏
- **苹果设备背景适配**：使用必应主题时，自动取壁纸顶部 5px 区域的平均色作为 `body` 背景色，避免滚动回弹时露出不协调的底色
- **月历与日程**：切换月份、点选日期添加日程，支持自定义时间选择器与删除确认
- **主题系统**：6 套配色（墨绿 / 靛蓝 / 紫罗兰 / 赭橙 / 青瓷 / 石墨），每套均提供深色版本；支持始终浅色 / 始终深色 / 跟随系统
- **必应每日壁纸**：新账号默认开启，壁纸固定为整页背景、不随页面滚动；开启后卡片切换为毛玻璃，并由 PHP GD 从壁纸中提取莫奈配色自动生成强调色
- **历史壁纸**：系统每天自动保存必应壁纸，可在「外观与显示」中直接点选任意历史壁纸或恢复每日壁纸；壁纸描述会拆分场景、地点与署名展示
- **显示秒钟**：可在「外观」中开启，主进度条上方的时间将精确到秒
- **问候语与每日诗句**：按时间段显示「上午好，xxx」，用户名可在设置中修改；首屏问候语与诗句在上方留白区域居中，下方随机诗句每 24 小时更新一次，诗句库仅由管理员在后台维护；壁纸模式下副标题改为显示壁纸图片描述
- **CSV 导入**：在设置中导入课程表，仅覆盖课程，日程与待办保留
- **入场动画**：从登录页进入首页时播放一次整页淡入与轻微上移，卡片随后错开浮现
- **响应式与手势**：自适应布局，隐藏全部滚动条，禁止长按选词与双指缩放，保留浏览器双击放大

---

## 🗂️ 目录结构

```
schedule/
├── index.html         # 主应用：课程、日程、待办、设置
├── login.html         # 登录 / 注册页（必应壁纸主题）
├── admin.html         # 管理后台：数据概览与用户列表
├── api.php            # 单入口 API：账号、课程、日程、待办、设置、壁纸、后台
├── wallpaper.php      # 每日壁纸抓取与莫奈取色（可配置为定时任务）
├── schedule.json      # 默认课程表模板（注册新用户时复制）
├── user.json          # 默认个人设置模板（诗句库等）
├── users.json         # 账号列表，首次运行自动创建
├── poems.json         # 全局诗句库，仅后台可编辑
├── data/              # 每个用户独立的数据目录（自动生成并禁止直接访问）
│   └── {userId}/
│       ├── schedule.json   # 该用户的课程 / 日程 / 待办
│       └── profile.json    # 显示名 / 配色 / 诗句 / 壁纸选择 / 每日签文 / 显示选项
├── wallpaper.json     # 必应壁纸 URL 与配色方案（运行 wallpaper.php 后生成）
├── wallpaper_history.json # 自动归档的历史壁纸（最多 90 天）
├── .htaccess          # 拒绝 Apache 直接访问上述 JSON
└── README.md
```

---

## 🚀 快速开始

### 环境要求

- PHP **7.4+**，需要 **GD** 扩展（用于壁纸莫奈取色）
- 目录对 PHP 进程可写（需要写入 `users.json`、`data/`、`wallpaper.json`、`wallpaper_history.json`）
- 现代浏览器（Chrome / Edge / Safari / Firefox）

### 部署

1. 将整个目录放到站点根目录
2. 给 PHP 进程授予目录写权限
3. Apache 会自动使用 `.htaccess` 拦截对 `schedule.json`、`user.json`、`users.json`、`wallpaper.json`、`wallpaper_history.json`、`poems.json` 及 `data/` 目录的直接访问
4. Nginx 需自行添加规则：

```nginx
location ~ ^/(schedule|user|users|wallpaper|wallpaper_history|poems)\.json$ {
    deny all;
}
location ^~ /data/ {
    deny all;
}
```

5. 首次运行会自动创建 `users.json` 与默认管理员账号：**admin / admin123**，请登录后立即在「账户与安全」中修改密码
6. 若需要使用必应每日壁纸，运行 `php wallpaper.php` 或直接访问 `wallpaper.php` 生成 `wallpaper.json`
7. `wallpaper.php` 会先检查 `wallpaper.json` 中是否已有当天数据：已有则直接跳过，没有才请求必应；每次生成都会把当天壁纸追加到 `wallpaper_history.json`，因此可以安全地配置为每日定时任务或直接通过 URL 触发
7. 通行密钥依赖 WebAuthn，需要 **HTTPS** 环境（`localhost` 调试除外）；添加后可在登录页使用 Apple 通行密钥登录

---

## 🖼️ 每日壁纸与莫奈取色

`wallpaper.php` 会调用必应每日壁纸接口获取当天图片，下载后用 GD 缩放采样，从画面中提取主色调并生成浅色 / 深色两套配色，最终写入 `wallpaper.json`：

```json
{
  "version": 1,
  "date": "2026-12-06",
  "url": "https://www.bing.com/th?id=...",
  "title": "…",
  "copyright": "…",
  "colors": {
    "light": { "primary": "#…", "primaryHover": "#…", "onPrimary": "#…", "primaryContainer": "#…", "onPrimaryContainer": "#…" },
    "dark":  { "primary": "#…", "primaryHover": "#…", "onPrimary": "#…", "primaryContainer": "#…", "onPrimaryContainer": "#…" }
  },
  "updatedAt": "2026-12-06T06:00:00+00:00"
}
```

配置每日定时任务（示例为每天 06:05 运行）：

```cron
5 6 * * * /usr/bin/php /path/to/schedule/wallpaper.php >/dev/null 2>&1
```

- 只记录图片 URL 与配色，不在本地保存图片
- 每个用户选择的历史壁纸保存在 `data/{userId}/profile.json` 的 `wallpaperSelected` 字段，`getWallpaper` 会优先返回该壁纸
- 登录页同样使用必应壁纸主题：左侧为表单卡片，右侧居中显示拆分后的壁纸场景、地点与署名
- 可直接通过 URL 触发，无需 token；当天已有数据时会返回 `skipped: true` 并跳过网络请求

---

## 📦 数据文件

### 模板文件

- `schedule.json`：默认课程表模板，注册新用户时只复制其中的 `courses` 部分，日程与待办从空开始
- `user.json`：默认个人设置模板，提供配色等；新用户的显示名会替换为注册用户名，并默认开启必应壁纸
- `poems.json`：全局诗句库，首次运行自动创建，仅管理员可在后台编辑

### `users.json`

账号列表，首次运行自动创建。密码使用加盐 MD5 存储，不保存明文：

```json
{
  "version": 1,
  "users": [
    {
      "id": "a1b2c3d4e5f60718",
      "username": "admin",
      "usernameKey": "admin",
      "passwordHash": "…",
      "role": "admin",
      "passkeys": [],
      "createdAt": "2026-12-06T00:00:00+00:00",
      "lastLoginAt": "2026-12-06T00:00:00+00:00"
    }
  ]
}
```

### `poems.json`

全局诗句库，所有账号共用，仅管理员可在后台修改：

```json
{
  "version": 1,
  "poems": ["人生若只如初见，何事秋风悲画扇。", "空山新雨后，天气晚来秋。"]
}
```

### 每用户数据目录 `data/{userId}/`

**`schedule.json`**：该用户独立的课程、日程与待办。

```json
{
  "courses": {
    "days": ["星期一", "星期二", "星期三", "星期四", "星期五", "星期六"],
    "rows": [
      { "time": "8:00~8:45", "cells": { "星期一": "语文", "星期二": "生物" } }
    ]
  },
  "events": [{ "id": "…", "date": "2026-12-01", "title": "值日", "time": "07:30" }],
  "todos":  [{ "id": "…", "text": "交作业", "done": false }],
  "meta": { "version": 1, "createdAt": "…", "updatedAt": "…" }
}
```

单元格可以是字符串，也可以是对象，用于承载备注与值班老师：

```json
{ "subject": "晚自习", "teacher": "何杨", "note": "第一节晚自习" }
```

**`profile.json`**：该用户的显示名、配色、壁纸选择、每日签文与显示选项。当前诗句记录保存在 `poem` 中，诗句库则统一来自 `poems.json`。

```json
{
  "name": "同学",
  "theme": "moss",
  "colorMode": "system",
  "wallpaper": true,
  "wallpaperSelected": "",
  "showSeconds": false,
  "poem": { "date": "2026-12-01", "text": "空山新雨后，天气晚来秋。" },
  "fortune": { "date": "2026-12-01", "result": "小吉" }
}
```

---

## 🔌 API

单入口，通过 `?action=` 区分，返回统一结构 `{ "ok": true, "data": … }`。除 `session`、`register`、`login`、`logout`、`getWallpaper`、`passkeyLoginOptions`、`passkeyLogin` 外，其余接口都需要登录。

| Action | 方法 | 说明 |
| --- | --- | --- |
| `session` | GET | 读取当前登录用户，未登录返回 `null` |
| `register` | POST | 注册并登录 `{ username, password }` |
| `login` | POST | 登录 `{ username, password }` |
| `passkeyLoginOptions` | POST | 获取通行密钥登录挑战（公开） |
| `passkeyLogin` | POST | 使用通行密钥登录（公开，WebAuthn 断言） |
| `passkeyRegisterOptions` | POST | 获取通行密钥注册选项（需登录） |
| `passkeyRegister` | POST | 注册通行密钥（需登录，WebAuthn 证明） |
| `passkeyList` | GET | 读取当前账号的通行密钥（最多一个） |
| `passkeyDelete` | POST | 删除通行密钥 `{ id }` |
| `logout` | POST | 退出登录 |
| `changePassword` | POST | 修改密码 `{ current, password }` |
| `getSchedule` | GET | 读取当前用户的课程、日程与待办 |
| `importCsv` | POST | 上传 CSV（字段名 `file`），覆盖课程部分 |
| `saveSchedule` | POST | 整体覆盖当前用户数据（JSON） |
| `addEvent` | POST | 新增日程 `{ date, title, time? }` |
| `deleteEvent` | POST | 删除日程 `{ id }` |
| `addTodo` | POST | 新增待办 `{ text }` |
| `toggleTodo` | POST | 勾选 / 取消 `{ id, done }` |
| `deleteTodo` | POST | 删除待办 `{ id }` |
| `getProfile` | GET | 读取当前用户信息 |
| `saveProfile` | POST | 增量更新 `{ name?, theme?, colorMode?, wallpaper?, showSeconds?, poem? }`；诗句库不可通过此接口修改 |
| `getWallpaper` | GET | 读取当前壁纸（已选择历史壁纸时返回该壁纸，否则返回每日壁纸；公开） |
| `getWallpaperHistory` | GET | 读取历史壁纸列表、每日壁纸与当前选择 |
| `selectWallpaper` | POST | 选择历史壁纸 `{ id }`；`id` 为 `daily` 或空时恢复每日壁纸 |
| `drawFortune` | POST | 抽取当日签文；同一天重复调用返回已有结果，概率与结果均由服务端决定 |
| `adminOverview` | GET | 管理后台数据概览与用户列表（仅管理员） |
| `adminGetPoems` | GET | 读取全局诗句库（仅管理员） |
| `adminSavePoems` | POST | 保存全局诗句库 `{ poems: [] }`（仅管理员） |

配置项：`PROFILE_THEMES` 控制可选配色，`PROFILE_COLOR_MODES` 控制明暗模式，`MAX_CSV_BYTES` 限制上传大小（1 MB），`PASSWORD_SALT` 为固定密码盐。

---

## 📥 CSV 格式

首行为表头：第一列是「时间」，其余列是星期；之后每行一个时段。

```csv
时间,星期一,星期二,星期三,星期四,星期五,星期六
8:00~8:45,语文,生物,英语,物理,英语,语文
8:55~9:40,物理,数学,化学,语文,体育,生物
```

- 时间统一写成 `开始~结束`（如 `8:00~8:45`），支持全角波浪号
- 单元格留空表示该时段无课
- 导入只替换课程表，已有日程与待办不受影响

---

## 🎛️ 设置

设置页使用左侧栏（移动端为顶部横排）划分板块：

| 板块 | 内容 |
| --- | --- |
| 👤 用户 | 修改显示名，保存后问候语立即更新 |
| 🔐 账户与安全 | 查看当前账号与角色、修改密码、添加 / 删除 Apple 通行密钥、退出登录；管理员可进入后台 |
| 🎨 外观与显示 | 明暗模式（始终浅色 / 始终深色 / 跟随系统）+ 6 套配色 |
| 🖼️ 背景 | 开启必应每日壁纸、查看当前壁纸、直接点选任意历史壁纸或恢复每日壁纸 |
| ⏱️ 时间显示 | 开启显示秒钟，主进度条上方时间精确到秒 |
| 📊 课程数据 | 导入 CSV，查看当前时段与天数 |

显示名、配色、明暗模式、壁纸与显示选项、当前诗句保存在当前用户的 `data/{userId}/profile.json`，其中配色与明暗模式同时缓存到 `localStorage` 以避免首屏闪色。诗句库统一由管理员在后台维护。

---

## 🛠️ 管理后台

管理员登录后可访问 `admin.html`（或从设置「账户与安全」中的「进入管理后台」进入），页面提供：

- 数据概览：注册用户、管理员、壁纸用户、课程时段、日程、待办、数据体积、最近登录
- 今日壁纸：日期、标题、描述与更新时间
- 诗句库：全局诗句编辑与保存，所有用户共用
- 用户列表：角色、显示名、主题、壁纸开关、课程 / 日程 / 待办数量、数据体积、注册与最近登录时间

默认管理员账号为 **admin / admin123**，首次运行自动创建；请登录后尽快修改密码。

> 密码按需求使用加盐 MD5（盐为 `llcjbx`）存储。该算法强度有限，建议使用较长且不重复的密码。

---

## 🔑 Apple 通行密钥

- 登录后进入「设置 → 账户与安全」，点击「添加 Apple 通行密钥」，按系统提示使用 Face ID / Touch ID 创建
- 登录页点击「使用 Apple 通行密钥登录」，选择通行密钥即可免密登录
- 通行密钥基于 WebAuthn，要求页面运行在 **HTTPS** 环境（`localhost` 调试除外）
- 服务端只保存凭据 ID 与公钥，不保存任何可用于登录的私钥；添加后按钮会切换为「删除 Apple 通行密钥」
- 每个账号仅保留一个通行密钥

---

## ⌨️ 交互与设计约束

- 无外部字体与图标库；图标均为内联 SVG
- 壁纸模式使用毛玻璃卡片，壁纸保持原始亮度，其余界面保持纯色
- 动画曲线使用 Material 3 的 `cubic-bezier`，包括倒计时、进度条、按钮显隐
- 长按不再触发文本选择（输入框与文本域除外）
- 双指缩放与双击放大均被禁用
- 所有滚动条隐藏，页面与列表仍可正常滚动
- 所有删除操作均需二次确认

---

## 🧪 兼容性

面向现代浏览器，使用了 CSS 变量、`grid`、`aspect-ratio`、`matchMedia` 等特性。
如需兼容较老的浏览器，请自行补充降级方案。

---

## 📄 说明

本项目基于Apache-2.0协议开源
