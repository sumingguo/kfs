# KFS 智能客服系统（ThinkPHP 5 + Workerman + Dify AI）

基于 ThinkPHP 5 的多商户在线客服系统（Workerman 长连接），接入 **Dify 工作流 API** 实现 AI 自动回复：访客消息 → 命中 AI 开关 → 调用 Dify `chat-messages` 流式接口 → SSE 回推给前端，未命中则转人工客服。

> 作者：苏明国 ｜ 2024.06–2026.07 在深圳市随你科技有限公司期间开发

## 功能概览

| 模块 | 说明 |
| :--- | :--- |
| AI 自动回复 `application/admin/controller/Event.php` | `difyAiApi()`：携带最近一次 `conversation_id` 调 Dify 流式接口，支持多轮上下文 |
| 客服工作台 | 访客会话、人工接管、消息记录、快捷回复、转接 |
| 多商户 / 多坐席 | 业务分组、坐席分配、权限管理 |
| 微信接入 `application/weixin` | 微信公众号/小程序客服消息 |
| 后台管理 `application/admin` | 事件配置、客服管理、评价、上传、系统设置 |
| 实时通讯 `service/` | Workerman 常驻进程（`php start.php start -d`） |

## 技术栈

- **语言**：PHP（ThinkPHP 5.0.24）
- **实时通讯**：Workerman / GatewayWorker
- **AI 能力**：Dify 工作流 API（`/v1/chat-messages`，SSE streaming，`conversation_id` 续接上下文）
- **数据库**：MySQL
- **推送**：Pusher
- **部署**：`run.sh` / `init.sh`

## 目录结构

```
application/
├── admin/controller/Event.php   # 事件处理 + difyAiApi() 调用 Dify
├── api/                         # 对外接口
├── service/                     # 客服服务端
├── weixin/                      # 微信客服
├── mobile/                      # 移动端
└── platform/                    # 平台管理
config/config.php                # 数据库 / 推送 / AI（ai_deploys）配置
service/                         # Workerman 常驻进程
install/data.sql                 # 安装 SQL
```

## 配置与运行

```bash
# 1. 配置 config/config.php
#    - 数据库、Pusher
#    - 'ai_deploys' => ['api_url' => 'http://<你的Dify地址>/v1/chat-messages',
#                        'token'   => '<Dify 应用 API Key>', 'enable' => true]
# 2. 导入 install/data.sql
# 3. 启动 Workerman 常驻进程
php service/start.php start -d
```

> 说明：仓库中的 Dify token、CloudBase token、服务器地址均已替换为占位符，请使用自己的配置。

## 我负责的部分

- 客服系统后端与 AI 接入：`difyAiApi()` 封装（流式响应、会话续接、失败兜底）
- 多商户/坐席权限与后台管理
- Workerman 实时通讯与部署脚本（`run.sh` / `init.sh`）
