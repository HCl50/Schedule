# 📚 Schedule
当前版本：V1.0.1

一个轻量的个人信息聚合平台：**原生前端 + PHP 单入口 API**，无需框架、无需数据库。
课程、日程、待办与用户偏好全部存放在服务端 JSON 中，换设备打开即是同一份数据。

界面遵循 Material You 的克制风格，动画统一使用非线性缓动，桌面与手机分别采用表格 / 卡片布局。

---

## ✨ 功能一览

- **实时课程状态**：上课中 / 课间 / 课前 / 已结束，剩余分钟数逐秒滚动更新，并预告下一节课
- **完整周课程表**：桌面端表格、移动端按天卡片，点击任意课程查看备注与值班老师
- **晚自习**：支持标注值班老师
- **节次预览**：点击尚未开始的节次，面板显示「距开课」倒计时与空进度条，「回到当前」按钮渐显；到点或点击按钮即渐隐退出
- **进度可视化**：当前课程主进度条 + 每节轨道底部细进度条，一切变化均带非线性过渡
- **待办事项**：新增、勾选、删除（删除前弹窗确认），空状态在列表区域水平垂直居中
- **月历与日程**：切换月份、点选日期添加日程，支持自定义时间选择器与删除确认
- **主题系统**：6 套配色（墨绿 / 靛蓝 / 紫罗兰 / 赭橙 / 青瓷 / 石墨），每套均提供深色版本；支持始终浅色 / 始终深色 / 跟随系统
- **必应每日壁纸**：可在「外观」中开启，壁纸固定为整页背景、不随页面滚动；开启后卡片切换为毛玻璃，并由 PHP GD 从壁纸中提取莫奈配色自动生成强调色
- **显示秒钟**：可在「外观」中开启，主进度条上方的时间将精确到秒
- **问候语与每日诗句**：按时间段显示「上午好，xxx」，用户名可在设置中修改；首屏问候语与诗句在上方留白区域居中，下方随机诗句每 24 小时更新一次，诗句库可自行编辑；壁纸模式下副标题改为显示壁纸图片描述
- **CSV 导入**：在设置中导入课程表，仅覆盖课程，日程与待办保留
- **响应式与手势**：自适应布局，隐藏全部滚动条，禁止长按选词与双指缩放，保留浏览器双击放大

---

## 🗂️ 目录结构

```
schedule/
├── index.html      # 单页前端：样式与脚本全部内联
├── api.php         # 单入口 API：课程 / 日程 / 待办 / 用户信息 / 壁纸
├── wallpaper.php   # 每日壁纸抓取与莫奈取色（可配置为定时任务）
├── schedule.json   # 课程、日程、待办（首次运行自动生成）
├── user.json       # 用户名、配色、明暗模式、显示选项、诗句（首次运行自动生成）
├── wallpaper.json  # 必应壁纸 URL 与配色方案（运行 wallpaper.php 后生成）
├── .htaccess       # 拒绝 Apache 直接访问上述 JSON
└── README.md
```

---

## 🚀 快速开始

### 环境要求

- PHP **7.4+**，需要 **GD** 扩展（用于壁纸莫奈取色）
- 目录对 PHP 进程可写（需要写入 `schedule.json`、`user.json`、`wallpaper.json`）
- 现代浏览器（Chrome / Edge / Safari / Firefox）

### 部署

1. 将整个目录放到站点根目录
2. 给 PHP 进程授予目录写权限
3. Apache 会自动使用 `.htaccess` 拦截对 `schedule.json`、`user.json`、`wallpaper.json` 的直接访问
4. Nginx 需自行添加规则：

```nginx
location ~ ^/(schedule|user|wallpaper)\.json$ {
    deny all;
}
```

5. 若需要使用必应每日壁纸，先手动运行一次 `php wallpaper.php` 生成 `wallpaper.json`，再在「外观」中开启对应开关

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
- 壁纸开关状态保存在 `user.json` 的 `wallpaper` 字段
- 若只能通过 URL 触发，请在 `wallpaper.php` 顶部把 `RUN_TOKEN` 改成随机密钥，再访问 `wallpaper.php?token=密钥`；`RUN_TOKEN` 留空时仅允许命令行运行

---

## 📦 数据文件

### `schedule.json`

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

### `user.json`

```json
{
  "name": "同学",
  "theme": "moss",
  "colorMode": "system",
  "wallpaper": false,
  "showSeconds": false,
  "poem": { "date": "2026-12-01", "text": "空山新雨后，天气晚来秋。" },
  "poems": ["人生若只如初见，何事秋风悲画扇。"]
}
```

---

## 🔌 API

单入口，通过 `?action=` 区分，返回统一结构 `{ "ok": true, "data": … }`。

| Action | 方法 | 说明 |
| --- | --- | --- |
| `getSchedule` | GET | 读取课程、日程与待办 |
| `importCsv` | POST | 上传 CSV（字段名 `file`），覆盖课程部分 |
| `saveSchedule` | POST | 整体覆盖数据（JSON） |
| `addEvent` | POST | 新增日程 `{ date, title, time? }` |
| `deleteEvent` | POST | 删除日程 `{ id }` |
| `addTodo` | POST | 新增待办 `{ text }` |
| `toggleTodo` | POST | 勾选 / 取消 `{ id, done }` |
| `deleteTodo` | POST | 删除待办 `{ id }` |
| `getProfile` | GET | 读取用户信息 |
| `saveProfile` | POST | 增量更新 `{ name?, theme?, colorMode?, wallpaper?, showSeconds?, poems?, poem? }` |
| `getWallpaper` | GET | 读取壁纸 URL 与配色（未生成时返回 `null`） |

配置项：`PROFILE_THEMES` 控制可选配色，`PROFILE_COLOR_MODES` 控制明暗模式，`MAX_CSV_BYTES` 限制上传大小（1 MB）。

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
| 👤 用户 | 修改用户名，保存后问候语立即更新 |
| 🎨 主题 | 明暗模式（始终浅色 / 始终深色 / 跟随系统）+ 6 套配色 |
| 🖼️ 背景 | 开启必应每日壁纸（毛玻璃卡片 + 壁纸取色） |
| ⏱️ 时间显示 | 开启显示秒钟，主进度条上方时间精确到秒 |
| 📝 随机诗句 | 编辑诗句库，每行一句；当前诗句被删除时自动重选 |
| 📊 课程数据 | 导入 CSV，查看当前时段与天数 |

用户名、配色、明暗模式、壁纸与显示选项、诗句均保存在 `user.json`，其中配色与明暗模式同时缓存到 `localStorage` 以避免首屏闪色。

---

## ⌨️ 交互与设计约束

- 无外部字体与图标库；图标均为内联 SVG
- 壁纸模式为提升可读性使用半透明遮罩与毛玻璃，其余界面保持纯色
- 动画曲线使用 Material 3 的 `cubic-bezier`，包括倒计时、进度条、按钮显隐
- 长按不再触发文本选择（输入框与文本域除外）
- 双指缩放被禁用，浏览器自带的双击放大保留
- 所有滚动条隐藏，页面与列表仍可正常滚动
- 所有删除操作均需二次确认

---

## 🧪 兼容性

面向现代浏览器，使用了 CSS 变量、`grid`、`aspect-ratio`、`matchMedia` 等特性。
如需兼容较老的浏览器，请自行补充降级方案。

---

## 📄 说明

本项目基于Apache-2.0协议开源
