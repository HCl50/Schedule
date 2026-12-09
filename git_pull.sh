#!/usr/bin/env bash
# 管理后台「拉取更新」：浅克隆 GitHub 主分支到临时目录，再同步到当前目录。
# 非 JSON 文件会被覆盖；已有 JSON 数据保持不动；GitHub 新增的 JSON 会一并补入。
set -euo pipefail

REPO_URL="https://github.com/HCl50/Schedule.git"
BRANCH="main"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")" && pwd)"
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

if command -v flock >/dev/null 2>&1; then
  exec 9>"${TMPDIR:-/tmp}/schedule-git-pull.lock"
  if ! flock -n 9; then
    echo "已有更新任务正在运行，请稍后再试。"
    exit 1
  fi
fi

export GIT_TERMINAL_PROMPT=0

echo "==> 目标目录: $SCRIPT_DIR"
echo "==> 仓库地址: $REPO_URL ($BRANCH)"

echo "==> 正在克隆..."
if ! git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$TMP_DIR/repo"; then
  echo "!! 克隆失败" >&2
  exit 1
fi
SRC_DIR="$TMP_DIR/repo"
REV="$(git -C "$SRC_DIR" rev-parse --short HEAD 2>/dev/null || echo unknown)"
rm -rf "$SRC_DIR/.git"

cd "$SCRIPT_DIR"

# 记录当前运行代码对应的提交，供后台展示
write_commit() {
  printf '%s\n' "$REV" > "$SCRIPT_DIR/.deployed-commit" 2>/dev/null || true
}

mapfile -d '' -t REMOTE_FILES < <(cd "$SRC_DIR" && find . -type f -print0)
if [[ ${#REMOTE_FILES[@]} -eq 0 ]]; then
  echo "!! 仓库文件列表为空，疑似克隆异常" >&2
  exit 1
fi

# 本地文件列表（排除 .git、运行时数据与更新脚本自身）
mapfile -d '' -t LOCAL_FILES < <(
  cd "$SCRIPT_DIR" && find . -type f \
    ! -path './.git/*' \
    ! -path './data/*' \
    ! -name '.htaccess' \
    ! -name '.deployed-commit' \
    ! -name 'git_pull.sh' \
    -print0
)

declare -A REMOTE_MAP=()
for f in "${REMOTE_FILES[@]}"; do
  REMOTE_MAP["${f#./}"]=1
done

NEW_JSON=0
OTHER_CHANGE=0
DELETED=0

# 1) 仓库 → 本地：新增 / 修改
for f in "${REMOTE_FILES[@]}"; do
  rel="${f#./}"
  [[ "$rel" == 'git_pull.sh' ]] && continue
  src="$SRC_DIR/$rel"
  if [[ "$rel" == *.json ]]; then
    if [[ ! -e "$SCRIPT_DIR/$rel" ]] || ! cmp -s "$src" "$SCRIPT_DIR/$rel"; then
      NEW_JSON=$((NEW_JSON + 1))
      echo "    [JSON 变化] $rel"
    fi
  else
    if [[ ! -e "$SCRIPT_DIR/$rel" ]] || ! cmp -s "$src" "$SCRIPT_DIR/$rel"; then
      OTHER_CHANGE=$((OTHER_CHANGE + 1))
      echo "    [文件变化] $rel"
    fi
  fi
done

# 2) 本地 → 仓库：删除检测（忽略 JSON，避免把运行时数据当成删除）
for f in "${LOCAL_FILES[@]}"; do
  rel="${f#./}"
  [[ "$rel" == *.json ]] && continue
  if [[ -z "${REMOTE_MAP[$rel]+x}" ]]; then
    DELETED=$((DELETED + 1))
    echo "    [本地删除] $rel"
  fi
done

echo "==> JSON 变化: $NEW_JSON | 其他变化: $OTHER_CHANGE | 本地删除: $DELETED"

if [[ $NEW_JSON -eq 0 && $OTHER_CHANGE -eq 0 && $DELETED -eq 0 ]]; then
  write_commit
  echo "==> 无任何变化，跳过更新。"
  exit 0
fi

echo "==> 开始更新..."

# 覆盖非 JSON（排除脚本自身，避免更新执行中的文件）
if command -v rsync >/dev/null 2>&1; then
  rsync -a --exclude='.git' --exclude='*.json' --exclude='git_pull.sh' "$SRC_DIR"/ "$SCRIPT_DIR"/
else
  for f in "${REMOTE_FILES[@]}"; do
    rel="${f#./}"
    [[ "$rel" == *.json || "$rel" == 'git_pull.sh' ]] && continue
    mkdir -p "$SCRIPT_DIR/$(dirname "$rel")"
    cp -af "$SRC_DIR/$rel" "$SCRIPT_DIR/$rel"
  done
fi

# 只补本地不存在的 JSON
for f in "${REMOTE_FILES[@]}"; do
  rel="${f#./}"
  [[ "$rel" == *.json ]] || continue
  if [[ ! -e "$SCRIPT_DIR/$rel" ]]; then
    mkdir -p "$SCRIPT_DIR/$(dirname "$rel")"
    cp -af "$SRC_DIR/$rel" "$SCRIPT_DIR/$rel"
    echo "    新增 JSON: $rel"
  fi
done

write_commit
echo "==> 完成：$REV"
