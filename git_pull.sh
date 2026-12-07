#!/usr/bin/env bash
# 管理后台「拉取更新」：从 GitHub 拉取主分支并覆盖代码文件。
# 已有 JSON 数据会原样保留；GitHub 上新增的 JSON 文件会一并拉取。
set -euo pipefail
cd "$(dirname "$0")"

REMOTE="git@github.com:HCl50/Schedule.git"
BRANCH="main"
WORK="$(mktemp -d)"
RESTORE_NEEDED=0

if command -v flock >/dev/null 2>&1; then
  exec 9>"${TMPDIR:-/tmp}/schedule-git-pull.lock"
  if ! flock -n 9; then
    echo "已有更新任务正在运行，请稍后再试。"
    exit 1
  fi
fi

restore_json() {
  if [ "$RESTORE_NEEDED" -eq 1 ] && [ -d "$WORK/backup" ]; then
    while IFS= read -r -d '' file; do
      if [ -f "$WORK/backup/$file" ]; then
        mkdir -p "$(dirname "$file")"
        cp -p "$WORK/backup/$file" "$file"
      fi
    done < "$WORK/json.list"
  fi
  rm -rf "$WORK"
}

trap restore_json EXIT

# 1. 备份并暂时移走已有 JSON，避免拉取时被远端版本覆盖或与新增文件冲突
find . -path ./.git -prune -o -type f -name '*.json' -print0 > "$WORK/json.list"
if [ -s "$WORK/json.list" ]; then
  RESTORE_NEEDED=1
  mkdir -p "$WORK/backup"
  while IFS= read -r -d '' file; do
    mkdir -p "$WORK/backup/$(dirname "$file")"
    mv "$file" "$WORK/backup/$file"
  done < "$WORK/json.list"
fi

# 2. 拉取远端并覆盖全部受版本控制的文件
export GIT_SSH_COMMAND="ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new"
git -c safe.directory="$PWD" fetch --prune "$REMOTE" "$BRANCH"
git -c safe.directory="$PWD" reset --hard FETCH_HEAD

# 3. 恢复原有 JSON；远端新增的 JSON 不受影响，会保留下来
restore_json
RESTORE_NEEDED=0
trap - EXIT

echo "更新完成：$(git rev-parse --short HEAD) $(git log -1 --pretty=%s)"
