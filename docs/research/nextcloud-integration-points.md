# What Nextcloud offers an app

Research done on 2026-12-16 for ADR 0002, against the Nextcloud 35/36
developer documentation, the AppAPI and server source on `main`/`master`, and
`nc_py_api`.

**[Documented]** means read in a docs page or source file. **[Inferred]** means
concluded from absence or from neighbouring code. Pages may shift: the docs
label 36 "upcoming".

## External Apps (AppAPI)

- **[Documented]** An ExApp is an HTTP service in any language. It implements
  `GET /heartbeat`, optionally `POST /init` (reporting progress to
  `PUT /ocs/v2.php/apps/app_api/ex-app/status`), and `PUT /enabled?enabled=1|0`,
  on which it registers and removes its UI.
- **[Documented]** Calls carry `AA-VERSION`, `EX-APP-ID`, `EX-APP-VERSION` and
  `AUTHORIZATION-APP-API` (base64 of `userid:secret`). The secret is injected as
  `APP_SECRET`. A user id in the header makes the ExApp act as that user.
- **[Documented]** Routes are declared in `info.xml` with access levels
  `PUBLIC`, `USER` or `ADMIN`. API scopes were removed in AppAPI 3.2.0.
- **[Documented]** Deployment: HaRP (Nextcloud 32+) is the deploy daemon, with a
  Kubernetes backend. The Docker Socket Proxy is deprecated in AppAPI 34, and the
  Nextcloud 36 admin manual says it is no longer managed. An ExApp image must
  carry `frpc` and HaRP's `start.sh`. `manual_install` is for development.
- **[Documented]** An ExApp gets environment variables and one volume,
  `/nc_app_<id>_data`. No database.
- **[Documented]** AppAPI's OCS routes cover: lifecycle, app config and
  preferences, notifications, occ commands, Talk bots, file actions, top menu,
  scripts and styles for the top menu, declarative settings, setup checks, and
  TaskProcessing providers (`api/v1/ai_provider/task_processing`).
- **[Documented]** A file action's handler receives `fileId`, `name`,
  `directory`, `mime`, `userId` and more. It can only answer with a redirect to
  the ExApp's own page; it cannot open a dialog in Files.
- **[Discrepancy]** The docs describe an events listener
  (`api/v1/events_listener`); `routes.php` on `main` has no such route.
- **[Inferred]** No AppAPI route exists for: Files New menu or template creators,
  Files sidebar tabs, Flow operations, Unified Search, Smart Picker, dashboard
  widgets. ExApps cannot inject JavaScript into the Files page.

## TaskProcessing

- **[Documented]** A provider registers with a custom task type: `id`, `name`,
  `description`, `input_shape`, `output_shape`. Shape types include TEXT, NUMBER,
  ENUM, FILE and lists of them. There is no nested object type.
- **[Documented, SDK code]** Since Nextcloud 33 the server calls an ExApp's
  `/trigger?providerId=…`. The provider fetches tasks
  (`/ocs/v2.php/taskprocessing/tasks_provider/next`), uploads output files
  (`…/{taskId}/file`) and reports the result (`…/{taskId}/result`).
- **[Documented]** Tasks are started through the OCS TaskProcessing API, from
  PHP (`IManager::scheduleTask`), or in the Assistant
  (`OCA.Assistant.openAssistantForm`).
- **[Inferred]** Whether the Assistant draws a usable form for a custom task
  type is not documented.

## Classic-app extension points

- **[Documented]** `ITemplateManager` (since 21): `registerTemplateFileCreator`,
  `createFromTemplate` with template fields (since 30), `listTemplateFields`
  (since 32). `FieldType`: `rich-text`, `checkbox`, `drop-down-list`,
  `picture`, `date`.
- **[Documented]** `@nextcloud/files`: `addNewFileMenuEntry`,
  `getSidebar().registerTab`. Version 4 supports Nextcloud 33+, version 3
  Nextcloud 26–32.
- **[Documented]** Flow: `IEntity`, `IOperation`/`ISpecificOperation`, and
  `OCA.WorkflowEngine.registerOperator`.
- **[Documented]** Unified Search: `OCP\Search\IProvider`. The Context Agent
  admin docs say every search provider is also available to it as a tool.
- **[Documented]** The Context Agent can use remote MCP servers
  (`streamable_http`), configured by an admin, with one token for all users.

## App Store

- **[Documented]** AGPL-3.0-or-later or a compatible licence; signed tarball
  with `appinfo/info.xml`; app id lowercase ASCII and underscores, at most 32
  characters; the name must not contain "Nextcloud"; support for the current
  Nextcloud release plus one. No restriction on language.

## Sources

- ExApp development: https://docs.nextcloud.com/server/latest/developer_manual/exapp_development/index.html
- Authentication: https://docs.nextcloud.com/server/latest/developer_manual/exapp_development/tech_details/Authentication.html
- Lifecycle: https://docs.nextcloud.com/server/latest/developer_manual/exapp_development/development_overview/ExAppLifecycle.html
- Deployment: https://docs.nextcloud.com/server/latest/developer_manual/exapp_development/tech_details/Deployment.html
- HaRP: https://github.com/nextcloud/HaRP
- File actions: https://docs.nextcloud.com/server/latest/developer_manual/exapp_development/tech_details/api/fileactionsmenu.html
- AppAPI routes: https://raw.githubusercontent.com/nextcloud/app_api/main/appinfo/routes.php
- AppAPI changelog: https://raw.githubusercontent.com/nextcloud/app_api/main/CHANGELOG.md
- AppAPI admin: https://docs.nextcloud.com/server/latest/admin_manual/exapps_management/AppAPIAndExternalApps.html
- TaskProcessing: https://docs.nextcloud.com/server/latest/developer_manual/digging_deeper/task_processing.html
- nc_py_api provider: https://github.com/cloud-py-api/nc_py_api/blob/main/nc_py_api/ex_app/providers/task_processing.py
- Assistant integration: https://docs.nextcloud.com/server/latest/developer_manual/digging_deeper/assistant_integration.html
- Templates: https://github.com/nextcloud/server/tree/master/lib/public/Files/Template
- Flow: https://docs.nextcloud.com/server/latest/developer_manual/digging_deeper/flow.html
- Search: https://docs.nextcloud.com/server/latest/developer_manual/digging_deeper/search.html
- `@nextcloud/files`: https://github.com/nextcloud-libraries/nextcloud-files
- Context Agent: https://docs.nextcloud.com/server/latest/admin_manual/ai/app_context_agent.html
- Webhook listeners: https://docs.nextcloud.com/server/latest/admin_manual/webhook_listeners/index.html
- Publishing: https://docs.nextcloud.com/server/latest/developer_manual/app_publishing_maintenance/publishing.html
