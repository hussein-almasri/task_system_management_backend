# API Contract

Base URL: `/api`. Login is limited to five attempts per minute per client IP. Unless noted otherwise, successful single-resource responses use
`{"data": ...}` and resource collections use `{"data": [...]}`. Collection endpoints
return all matching records in the stated order unless pagination is explicitly documented.

All routes other than `POST /api/login` require a Sanctum-authenticated, active user.
Role restrictions below refer to the authenticated user's role. Standard authentication
and authorization failures return a JSON `message`; validation failures return `message`
and `errors`.

## Auth

| Method & URL | Allowed roles | Request body / query | Success response keys |
|---|---|---|---|
| `POST /api/login` | Public | JSON: `email` (required, valid email), `password` (required string) | `message`, `token`, `user` (`id`, `name`, `email`, `role`, `department_id`) |
| `POST /api/logout` | Any active authenticated user | None | `message` |
| `GET /api/me` | Any active authenticated user | None | User model JSON: visible user columns (`id`, `name`, `email`, `status`, `role_id`, `department_id`, `created_at`, `updated_at`) plus loaded `role` and `department` model objects. Password is hidden. Role/department model keys: `id`, `name`, `description`, `created_at`, `updated_at`; `department` can be `null`. No `data` wrapper. |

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
| `GET /api/tasks/trash` | `admin` or `department_manager`. Optional query: `search` (LIKE match on title or description), `status`, `priority`; `department_id` may be supplied by admins only. Pagination: `page` (1 or greater), `per_page` (1–100, default 15). | Paginated `data[]`: task fields, creator and department snapshots from current relations, assignments, responsible assignee, and `deleted_at`; includes `links` and `meta`. Only soft-deleted tasks are returned. |
| `PATCH /api/tasks/{task}/restore` | `admin` or `department_manager`; managers are limited to their department. Numeric `task` path parameter. | `data`: active task resource. A restore records a `task_restored` history event; existing assignments, comments, attachments, and history are retained. Active tasks return `422`; archived or inaccessible tasks return `404`. |
| `DELETE /api/tasks/{task}/force` | `admin` or `department_manager`; managers are limited to their department. Numeric `task` path parameter; task must be soft-deleted. | `message` and `data` (`archive_id`, `archived_at`). The archival service is responsible for snapshotting and operational deletion. |

Task resource fields: `id`, `title`, `description`, `status`, `priority`, `due_date`,
`created_by`, `department_id`, `creator`, `department`, `created_at`, `updated_at`.
`comments_count`, `attachments_count`, and `assignments` are included only when loaded.
Each assignment uses the assignment keys documented under Assignments.

The trash list uses the same task fields, adds `deleted_at`, and always includes
`assignments[]` and `responsible_assignee` (or `null`). Pagination uses Laravel's
standard `links` and `meta` objects.

## Task Archives

Archive endpoints are available to `admin` and `department_manager` only.
Admins can see all archives; managers can see archives from their own department.
Managers without a department receive an empty list. Employees receive `403`.
Archive access is based on the saved department snapshot, not live operational
task, user, or department records.

| Method & URL | Request body / query | Success response keys |
|---|---|---|
| `GET /api/task-archives` | Optional `search` (LIKE match on archived title), `status`, `priority`; admins may also supply `source_department_id`. Pagination: `page` (1 or greater), `per_page` (1–100, default 15). Ordered by `archived_at` then `id`, descending. | Paginated `data[]` archive headers, with `links` and `meta`. |
| `GET /api/task-archives/{archive}` | Numeric archive ID. Inaccessible or missing archives return `404`. | `data`: the archive header and preserved `history[]`, `assignments[]`, `comments[]`, and `attachments[]`, each returned in deterministic order. Attachment metadata includes cleanup status, but never a storage path, cleanup error, or download link. |

Archive headers and details expose only snapshot fields and do not reconstruct
data from live operational records. Detail collections preserve source IDs;
comments deleted before archival are included with `comment_deleted_at`.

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

## Reports

`GET /api/reports` is available to active `admin`, `department_manager`, and
`employee` users. All filters are optional and validated:

| Query parameter | Accepted value |
|---|---|
| `from`, `to` | Inclusive calendar dates in `YYYY-MM-DD`; `from` must not be after `to` |
| `department_id` | Existing department ID; admins may select any department, managers may select only their own, employees may not supply this filter |
| `employee_id` | Existing employee user ID; managers may select only employees in their department, employees may select only themselves |
| `status` | `pending`, `in_progress`, `on_hold`, `completed`, or `cancelled` |
| `priority` | `low`, `medium`, `high`, or `urgent` |
| `interval` | `day`, `week`, or `month`; defaults to `day` |

Unknown filters and unauthorized department/employee combinations return `422`
validation errors. Snapshot metrics apply `from`/`to` to `tasks.created_at`.
Completion trends apply those dates to `task_history.created_at`. Without date
filters, snapshots cover all time and the trend covers the latest 30 calendar
days. Trend periods are zero-filled. All calendar boundaries use the application
timezone (`UTC` in the current configuration). `overdue_as_of` is `to`, when
provided, otherwise the current UTC calendar date. A due date is overdue only
when it is earlier than the start of that date; completed and cancelled tasks
are excluded. `status` and `priority` filter snapshot metrics; completion trends
represent transition events and are not filtered by current task status. Priority,
department, and employee filters still scope trend tasks.

Admins receive company-wide summaries and department/employee breakdowns.
Managers receive only their own department and its employees. Employees receive
only statistics for their own currently assigned tasks; the response omits
`department_statistics`.

The success response is wrapped in `data`:

```json
{
  "data": {
    "filters_applied": {
      "from": null,
      "to": null,
      "department_id": null,
      "employee_id": null,
      "status": null,
      "priority": null,
      "interval": "day",
      "snapshot_range": "all_time",
      "trend_from": "2026-11-18",
      "trend_to": "2026-12-17",
      "overdue_as_of": "2026-12-17",
      "timezone": "UTC"
    },
    "generated_at": "2026-12-17T16:44:50+00:00",
    "overview": {
      "total_tasks": 42,
      "completed_tasks": 18,
      "pending_tasks": 10,
      "in_progress_tasks": 8,
      "on_hold_tasks": 3,
      "cancelled_tasks": 3,
      "overdue_tasks": 4
    },
    "status_distribution": [
      {"status": "pending", "count": 10},
      {"status": "in_progress", "count": 8},
      {"status": "on_hold", "count": 3},
      {"status": "completed", "count": 18},
      {"status": "cancelled", "count": 3}
    ],
    "priority_distribution": [
      {"priority": "low", "count": 7},
      {"priority": "medium", "count": 16},
      {"priority": "high", "count": 13},
      {"priority": "urgent", "count": 6}
    ],
    "completion_trend": [
      {"period": "2026-12-17", "completion_count": 2}
    ],
    "department_statistics": [
      {
        "department_id": 4,
        "department_name": "Operations",
        "total_tasks": 12,
        "status_counts": {
          "pending": 3,
          "in_progress": 3,
          "on_hold": 1,
          "completed": 4,
          "cancelled": 1
        },
        "overdue_tasks": 2,
        "completion_rate": 36.36
      }
    ],
    "employee_statistics": [
      {
        "employee_id": 12,
        "employee_name": "Example Employee",
        "assigned_task_count": 5,
        "status_counts": {
          "pending": 1,
          "in_progress": 2,
          "on_hold": 0,
          "completed": 2,
          "cancelled": 0
        },
        "overdue_assigned_tasks": 1,
        "responsible_task_count": 3
      }
    ]
  }
}
```

Department completion rate is `completed_tasks / (total_tasks - cancelled_tasks) * 100`,
rounded to two decimal places; it is `0.0` when the denominator is zero. Employee
counts use distinct currently assigned tasks and are not historical workload or
productivity measures. Completion trend counts recorded transitions into
`completed` from `status_changed` scalar values or `task_updated` JSON values.
It excludes `task_created` events and does not guarantee complete historical
performance because history coverage depends on recorded events.
