# API Contract

Base URL: `/api`. Login is limited to five attempts per minute per client IP. Unless noted otherwise, successful single-resource responses use
`{"data": ...}` and resource collections use `{"data": [...]}`. Collection endpoints
return all matching records in the stated order; they are not paginated.

All routes other than `POST /api/login` require a Sanctum-authenticated, active user.
Role restrictions below refer to the authenticated user's role. Standard authentication
and authorization failures return a JSON `message`; validation failures return `message`
and `errors`.

## Auth

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `POST /api/login` | Public | JSON: `email` (required, valid email), `password` (required string) | `message`, `token`, `user` (`id`, `name`, `email`, `role`, `department_id`) |
| `POST /api/logout` | Any active authenticated user | None | `message` |
| `GET /api/me` | Any active authenticated user | None | User model JSON: visible user columns (`id`, `name`, `email`, `email_verified_at`, `status`, `role_id`, `department_id`, `created_at`, `updated_at`) plus loaded `role` and `department` model objects. Password and remember token are hidden. Role/department model keys: `id`, `name`, `description`, `created_at`, `updated_at`; `department` can be `null`. No `data` wrapper. |

`POST /api/login` returns `403` with `message` for an inactive account. Invalid credentials
are validation errors. The `role` value in the login response is the role name string.

## Roles

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `GET /api/roles` | `admin` | None | `data[]`: `id`, `name`, `description` |

## Departments

All department routes are restricted to `admin`.

| Method & URL | Request body / query | Success response keys |
|---|---|---|
| `GET /api/departments` | None | `data[]`: `id`, `name`, `description`, `created_at`, `updated_at` |
| `POST /api/departments` | JSON: `name` (required string, max 255, unique), `description` (optional nullable string, max 255) | `data`: department fields above |
| `GET /api/departments/{department}` | Numeric `department` path parameter | `data`: department fields above |
| `PUT /api/departments/{department}` | Numeric `department` path parameter. JSON: `name` (required string, max 255, unique except current record), `description` (optional nullable string, max 255) | `data`: department fields above |

## Users

`GET` list/detail are available to `admin` and `department_manager`; create/update/status
are `admin` only. Managers see only employees in their own department; requesting another
user returns `404`.

| Method & URL | Request body / query | Success response keys |
|---|---|---|
| `GET /api/users` | None | `data[]`: `id`, `name`, `email`, `status`, `role_id`, `department_id`, `role` (`id`, `name`), `department` (`id`, `name`) or `null`, `created_at`, `updated_at` |
| `GET /api/users/{user}` | Numeric `user` path parameter | `data`: user fields above |
| `POST /api/users` | JSON: `name` (required string, max 255), `email` (required valid unique email, max 255), `password` (required string, 8–128 chars), `role_id` (required existing role ID), `department_id` (nullable existing department ID), `status` (optional `active` or `inactive`; defaults to `active`). Non-admin roles require a department; supported roles are `admin`, `department_manager`, `employee`. | `data`: user fields above; password is not returned |
| `PUT /api/users/{user}` | Numeric `user` path parameter. Any subset of `name`, `email`, `password`, `role_id`, `department_id`, `status` may be supplied; at least one field is required. Field constraints match create (email uniqueness excludes this user). | `data`: user fields above; password is not returned |
| `PATCH /api/users/{user}/status` | Numeric `user` path parameter. JSON: `status` (required `active` or `inactive`) | `data`: user fields above; password is not returned |

## Tasks

Task reads are available to `admin`, `department_manager`, and `employee`. Task creation,
update, and deletion are limited to `admin` and `department_manager`. Visibility is
scoped: admins can view any task; managers can view tasks in their department; employees
can view tasks assigned to them in their department. Tasks outside the caller's
visibility return `404`.

| Method & URL | Request body / query | Success response keys |
|---|---|---|
| `GET /api/tasks` | Optional query: `status` (`pending`, `in_progress`, `on_hold`, `completed`, `cancelled`), `priority` (`low`, `medium`, `high`, `urgent`), `search` (string, max 255; LIKE match on title or description); `department_id` (existing department ID, applied only for admins; prohibited for other roles). | `data[]`: task fields below, including loaded `creator` (`id`, `name`) and `department` (`id`, `name`). Count and assignment fields are omitted on this endpoint. |
| `GET /api/tasks/{task}` | Numeric `task` path parameter | `data`: task fields below, plus `comments_count`, `attachments_count`, `assignments[]` |
| `POST /api/tasks` | `admin` or `department_manager`. JSON: `title` (required string, max 255), `description` (required string), `status` (optional: `pending`, `in_progress`, `on_hold`, `completed`, `cancelled`), `priority` (optional: `low`, `medium`, `high`, `urgent`), `due_date` (optional nullable date), `department_id` (required existing ID for admin; optional existing ID for manager and must match their department if supplied). | `data`: task fields below, including loaded `creator` and `department`; count and assignment fields are omitted. |
| `PUT /api/tasks/{task}` | `admin` or `department_manager`. Numeric `task` path parameter. JSON accepts any subset of `title`, `description`, `status`, `priority`, `due_date`, `department_id`; at least one is required. Constraints and enums match task creation. Managers cannot change the department. | `data`: task fields below, including loaded `creator` and `department`; count and assignment fields are omitted. |
| `DELETE /api/tasks/{task}` | `admin` or `department_manager`. Numeric `task` path parameter. | `204` with no body when soft-deleted. The task row and related history/records remain in the database; normal task queries and route binding no longer return it. |

Task resource fields: `id`, `title`, `description`, `status`, `priority`, `due_date`,
`created_by`, `department_id`, `creator`, `department`, `created_at`, `updated_at`.
`comments_count`, `attachments_count`, and `assignments` are included only when loaded.
Each assignment uses the assignment keys documented under Assignments.

## Status

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `PATCH /api/tasks/{task}/status` | `admin`, `department_manager`, `employee`, subject to task visibility | Numeric `task` path parameter. JSON: `status` (required; one of `pending`, `in_progress`, `on_hold`, `completed`, `cancelled`). The requested state must differ from the current state and follow an allowed transition. | `data`: task fields, including loaded `creator` (`id`, `name`) and `department` (`id`, `name`); count and assignment fields are omitted. |

Allowed transitions: `pending` → `in_progress`, `on_hold`, `cancelled`;
`in_progress` → `on_hold`, `completed`, `cancelled`, `pending`;
`on_hold` → `in_progress`, `cancelled`, `pending`;
`completed` → `in_progress`, `pending`;
`cancelled` → `pending`, `in_progress`.

## History

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `GET /api/tasks/{task}/history` | `admin`, `department_manager`, `employee`, subject to task visibility | Numeric `task` path parameter | `data[]`: `id`, `task_id`, `user_id`, `action`, `old_value`, `new_value`, `created_at`, `user` (`id`, `name`) or `null`. Ordered by descending history ID. |

## Assignments

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `GET /api/tasks/{task}/assignments` | `admin`, `department_manager`, `employee`, subject to task visibility | Numeric `task` path parameter | `data[]`: `id`, `user_id`, `user` (`id`, `name`, `email`), `is_responsible`, `assigned_at` |
| `POST /api/tasks/{task}/assignments` | `admin`, `department_manager`; admin can manage any task, manager only tasks in their department | Numeric `task` path parameter. JSON: `user_ids` (required non-empty list of distinct existing user IDs), `responsible_user_id` (required existing user ID included in `user_ids`). Selected users must be active employees with a department; managers can select only employees in their department. | `data[]`: assignment fields above |

## Comments

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `GET /api/tasks/{task}/comments` | `admin`, `department_manager`, `employee`, subject to task visibility | Numeric `task` path parameter | `data[]`: `id`, `task_id`, `user_id`, `comment`, `created_at`, `user` (`id`, `name`, `role_id`, `role` (`id`, `name`) or `null`) |
| `POST /api/tasks/{task}/comments` | `admin`, `department_manager`, `employee`, subject to task visibility | Numeric `task` path parameter. JSON: `comment` (required string, max 2000) | `201`, `data`: comment fields above |

## Attachments

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `GET /api/tasks/{task}/attachments` | `admin`, `department_manager`, `employee`, subject to task visibility | Numeric `task` path parameter | `data[]`: `id`, `task_id`, `uploaded_by` (integer), `file_name`, `mime_type` (string or `null`), `file_size`, `created_at`, `uploader` (`id`, `name`) or `null` |
| `POST /api/tasks/{task}/attachments` | `admin`, `department_manager`, `employee`, subject to task visibility | `multipart/form-data`: `file` (required, max 10,240 KB; extensions: `pdf`, `doc`, `docx`, `xls`, `xlsx`, `csv`, `txt`, `png`, `jpg`, `jpeg`, `webp`, `zip`) | `201`, `data`: attachment fields above |
| `GET /api/tasks/{task}/attachments/{attachment}/download` | `admin`, `department_manager`, `employee`, subject to task visibility and attachment belonging to task | Numeric `task` and `attachment` path parameters | File download response (binary; not JSON) |

## Notifications

Users can access only their own notifications.

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `GET /api/notifications` | `admin`, `department_manager`, `employee` | Optional query: `unread_only` (boolean; when true, only unread notifications are listed; invalid values return `422`) | `data[]`: `id`, `user_id`, `task_id`, `type`, `title`, `message`, `is_read`, `created_at`; `meta`: `unread_count` |
| `PATCH /api/notifications/read-all` | `admin`, `department_manager`, `employee` | None | `message`, `updated_count` |
| `PATCH /api/notifications/{notification}/read` | `admin`, `department_manager`, `employee`; notification must belong to caller | Numeric `notification` path parameter. No body. | `data`: notification fields above |
