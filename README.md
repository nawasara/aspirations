# Nawasara Aspirations

Citizen complaint and aspiration channel for the Nawasara framework. It is the backend behind **Lapor Bunda** in the GO super-app for Kabupaten Ponorogo.

A citizen files a report from their phone. It is dispatched to the responsible department automatically, worked on under a binding SLA, verified by a superior inside that department, and handed back to the citizen to rate.

---

## What it does

- **Automatic dispatch.** A report reaches the responsible OPD the moment it arrives. There is no central inbox in front of it.
- **Three SLA clocks.** First response, resolution, and verification, each stamped on arrival and escalated hourly when missed.
- **In-department verification.** The officer nominates their own Kabid, who approves or returns the work. Nobody can approve their own.
- **Per-OPD isolation.** Enforced by a global scope, not by where-clauses.
- **Anonymous reporting.** Hides the name from staff, never the reporter from the system.
- **Duplicate detection.** Offers "Saya Juga Mengalami" instead of blocking.
- **Content screening.** Flags profanity and slurs for review, never rejects.
- **Photo evidence.** Stored in MinIO behind short-lived presigned URLs.

## Status (unreleased, after v0.9.12)

| Feature | State |
|---|---|
| Evidence photo `caption` (staff upload, staff + citizen resources, panel) | ✅ |
| `location_source` (`gps` \| `manual`) on report submission | ✅ |
| SLA warnings: config-driven window, verifier gets overdue, optional Telegram | ✅ |
| `incident_address` as its own column (still merged into `description` by the app) | ⏳ |
| Personal Telegram for officers (`users.telegram_chat_id`) | ⏳ needs a core change |
| OPD admin management by app token (`/api/v1/aspirations/opds`) | ✅ |
| Executive dashboard: overview, monthly, yearly (`/api/v1/staff/aspirations/dashboard/*`) | ✅ |

## Installation

```bash
composer require nawasara/aspirations

php artisan migrate
php artisan db:seed --class="Nawasara\Aspirations\Database\Seeders\PermissionSeeder"
php artisan db:seed --class="Nawasara\Aspirations\Database\Seeders\CategorySeeder"
```

The category seeder reports any category whose OPD is missing from the registry. Those categories cannot be dispatched automatically, so reports on them stop at the front door until the department is registered.

```bash
# Registers the five OPD this package's categories point at
php artisan db:seed --class="Nawasara\Registry\Database\Seeders\OpdSeeder"
```

### Sample data (development only)

An empty panel cannot be judged. Every list looks fine when there is nothing in it, and the states that actually break are the ones no empty database produces.

```bash
php artisan db:seed --class="Nawasara\Aspirations\Database\Seeders\SampleReportSeeder"
```

16 reports across every status, with photos, timelines, internal notes, ratings and support counts. It refuses to run in production, and every row it creates is coded `LBX-…` so `purge()` can remove exactly those and nothing else. Without a marker like that, sample and real data cannot be told apart once they mix.

The distribution is deliberately uneven: real queues pile up in `in_progress` and only a couple of reports are ever overdue. One report per status looks tidy and hides precisely what needs testing.

Re-running it replaces the sample rows rather than duplicating them.

## Requirements

| Package | Used for |
|---|---|
| `nawasara/api` | `api.citizen` and `api.staff` JWT middleware |
| `nawasara/citizen` | Reporter profile and email |
| `nawasara/registry` | OPD master and `ScopedToOpd` |
| `nawasara/notification` | Notifying citizens |

## Configuration

Most numbers are **admin-editable at runtime** through `nawasara_settings`. The config values are only the starting point and the fallback.

| Setting | Default | Where |
|---|---|---|
| Reports per citizen per day | 5 | Panel |
| Photos per report | 3 | Panel |
| Max photo size | 2048 KB | Panel |
| Description length | 500 | Panel |
| Duplicate radius | 50 m | Panel |
| Duplicate window | 7 days | Panel |
| First-response deadline | 72 h | Panel |
| Verification deadline | 48 h | Panel |
| Auto-close without rating | 7 days | Panel |
| Reopen threshold | 2 stars | Panel |

Read them through `Nawasara\Aspirations\Support\Settings`, never `config()` directly. The config path is the fallback, not the source of truth.

### Storage

Server credentials live in **Vault**, not in `.env`, under the group `minio` (Pengaturan, then Vault). An admin fills in the endpoint, access key and secret key there. The Test button writes a probe object and deletes it again, so a read-only key fails at setup rather than on the first citizen upload.

The bucket this package writes to is its own:

```php
// config/nawasara-aspirations.php
'storage' => [
    'disk'   => 'minio',
    'bucket' => 'nawasara-aspirations',
],
```

Written plainly rather than through `env()`. The bucket name is not a secret and does not differ between environments, so an env var would only add a second place to look when the value in effect turns out not to be the expected one.

One MinIO server, one set of keys, a bucket per package. The bucket actually used is recorded on each attachment row, so changing this setting later does not orphan existing photos.

Photos are stored **without metadata** (security audit 15 October 2026, finding S11). EXIF is read first into `captured_at/lat/lng`, then JPEG and PNG are re-encoded with GD after applying the EXIF orientation, and the extension comes from the detected MIME type, never from the client's filename. The production image builds GD without WebP, so WebP falls back to dropping the `EXIF` and `XMP ` chunks from the RIFF container. A photo that cannot be processed is rejected rather than stored as-is, because storing the original means storing its GPS. Photos uploaded before this change are cleaned once with `php artisan aspirations:strip-photo-metadata` (`--dry-run` to count first).

The bucket must be **private**. Citizen photos carry faces, plates and the inside of people's homes, so access is always through presigned URLs with a short TTL. Use credentials scoped to this server's buckets, not a MinIO admin key.

### Geocoding

Optional. Without a key the package runs on `NullGeocoder`: reports still arrive, still dispatch, and still get handled. Only the area columns stay empty.

```env
ASPIRATIONS_GEOCODER=google
ASPIRATIONS_GOOGLE_MAPS_KEY=...
```

The key stays server-side. A key compiled into an APK can be extracted and spent by strangers on the regency's account, which is why lookups run in a job here rather than on the phone.

## API

### Public (no account at all)

| Method | Path |
|---|---|
| `GET` | `/api/v1/aspirations/reports/map` |

The only aspirations endpoint that is open without a token. It has two shapes: a per-district tally, or the reports inside one district.

Pass `lat` and `lng` (and optionally `radius`, default 5000 m) and each report also carries `distance_meters`, for the app's "reports near you" panel.

Note: **report coordinates are never returned, and the distance is rounded on purpose.** Exact distances taken from three positions are enough to trilaterate the report's location, which is the very thing withholding the coordinates protects. Rounding leaves a circle instead of a point: 50 m steps below 100 m, 10 m above. Close range is rounded more coarsely, not less, because that is where a small circle nearly names a single house.

Reports without coordinates stay in the list with `distance_meters: null` rather than being dropped. Most older reports have no point, and hiding them would make the panel look empty when it is not.

Privacy filtering for this endpoint lives in one place, `Services\PublicMap`. Sensitive categories, flagged reports, reporter names, descriptions, and photos never appear here.

### Citizen (behind `api.citizen`)

| Method | Path |
|---|---|
| `GET` | `/api/v1/aspirations/categories` |
| `GET` | `/api/v1/aspirations/reports` (`?unrated=1` = resolved and not yet rated, oldest first; `per_page` 1–50) |
| `POST` | `/api/v1/aspirations/reports` |
| `GET` | `/api/v1/aspirations/reports/similar` |
| `GET` | `/api/v1/aspirations/reports/feed` |
| `GET` | `/api/v1/aspirations/reports/{code}` |
| `GET` | `/api/v1/aspirations/reports/{code}/public` |
| `POST` | `/api/v1/aspirations/reports/{code}/photos` |
| `POST` | `/api/v1/aspirations/reports/{code}/rate` |
| `POST` | `/api/v1/aspirations/reports/{code}/support` |
| `DELETE` | `/api/v1/aspirations/reports/{code}/support` |

**Other citizens' reports never carry coordinates, address or reporter name**
(security audit 15 October 2026, finding T5). `similar` answers with
`SimilarReportResource` (code, title, status, category, support count and a
rounded `distance_meters`); `/public` and the support endpoints answer with
`OthersReportResource` unless the caller owns the report, in which case the
full `ReportResource` comes back. Both are allow-lists: a new column on
`Report` does not leak until someone adds it there on purpose.

`similar` and `/public` (plus support, sharing its counter) have their own
limiters on top of `throttle:nawasara-citizen`, configured under
`rate_limits` (`ASPIRATIONS_SIMILAR_*`, `ASPIRATIONS_PUBLIC_DETAIL_*`):
`similar` accepts any point, so it is the easiest way to sweep an area, and
report codes are sequential.

#### `location_source` on `POST /reports`

| Value | Meaning | `location_accuracy` |
|---|---|---|
| `gps` | locked when the shutter was pressed | metres, from GPS |
| `manual` | the citizen pointed at a map | always stored as `null` |
| *(no point)* | no coordinates at all | `null`; `location_source` is stored `null` too |

Exposed as `location.source` on `ReportResource` (owner) and `StaffReportResource`, and as a badge on the panel detail page. Not on `OthersReportResource`, which carries no coordinates anyway.

Decisions worth keeping (`Support\LocationSource`):

- **Absent means `gps` when there is a point.** Older app builds could only send GPS points (the API contract says the citizen cannot move the pin), so their reports keep reading exactly as before. The migration backfills `gps` on existing rows that have coordinates, for the same reason.
- **No point means `null`, not `gps`.** "No point" is a third state, not a broken GPS fix; the officer should fall back to the written address.
- **Accuracy sent with `manual` is discarded, not rejected.** Any number there (0, 999, a map radius) brings back exactly the problem this key solves. Rejecting instead would make a citizen lose a valid report over an app bug.
- **`manual` without `latitude`/`longitude` is rejected (422).** A pointed location without a point means nothing.

### Staff (behind `api.staff`)

| Method | Path |
|---|---|
| `GET` | `/api/v1/staff/aspirations/reports` |
| `GET` | `/api/v1/staff/aspirations/reports/verification-queue` |
| `GET` | `/api/v1/staff/aspirations/reports/{code}` |
| `POST` | `/api/v1/staff/aspirations/reports/{code}/start` |
| `POST` | `/api/v1/staff/aspirations/reports/{code}/submit` |
| `POST` | `/api/v1/staff/aspirations/reports/{code}/approve` |
| `POST` | `/api/v1/staff/aspirations/reports/{code}/reject` |
| `POST` | `/api/v1/staff/aspirations/reports/{code}/evidence` |

Reports are addressed by their public `code` (`LB-2026-08-0412`), never by id. Sequential ids in a URL invite guessing at other people's reports.

#### `GET /api/v1/staff/aspirations/opd/employees` (OPD admin)

Employees of the caller's own OPD with their Lapor GO status, for an OPD admin (`aspirations.verifier.manage`): `nip`, `name`, `jabatan`, `jenis_jabatan`, `is_struktural`, `unit`, `officer_role` (already an officer), `pending_role` (already proposed), `synced_at`. The admin picks whom to propose (Ajukan Petugas Baru) instead of typing a NIP from memory. `?q=` searches name, NIP, jabatan, unit; 25 per page, structural posts first.

- **The plain colleague list for every employee is in Registry**: `GET /api/v1/staff/registry/opd/employees`. It was opened here in v0.9.20 and closed again in v0.9.21 once it moved. The list itself comes from Registry's `OpdEmployeeDirectory`, so the two cannot drift apart; only the two GO columns are added here.
- **Own OPD only, fail-closed**: `MembershipResolver::opdIdFor()`; no membership means an empty list with `reason: not_linked_to_opd`.
- **Pending is checked across all OPDs**, because `MembershipRequestService::submit` rejects a NIP pending anywhere.
- **Jabatan helps choose, it does not decide.** Approval stays with the Registry admin, and the directory is still filling up, so people missing from it can still be proposed by typing their NIP. The exception is the verifier role, which the admin can assign directly by NIP (below).

#### `POST|DELETE /api/v1/staff/aspirations/opd/members/{id}/verifier` (OPD admin)

Appoint or revoke a verifier (`lapor-opd-kabid`) in the caller's own OPD. `{id}` is a Nawasara user id **or an 18-digit NIP** (since v0.9.23). Response: `{ id, nip, is_verifier, provisioned }` on assign, `{ id, nip, is_verifier, membership_deactivated }` on revoke.

- **By NIP, the account is created on the spot**: the employee is provisioned from the Keycloak directory, linked to the OPD, and given the role in one transaction, without a Registry approval. Requested by the GO panel team and approved on 15 Dec 2026.
- **SIMAS decides the OPD, not the admin.** The NIP must be in `SimasProfile` with `simas_opd_id` equal to the admin's OPD, otherwise 404, the same answer as a person who does not exist. SIMAS is checked *before* the Kisara account, so the 422 `no_kisara_account` cannot reveal that a NIP from another OPD exists.
- **409 `linked_to_other_opd`** when the employee is still a member of another OPD. A transfer stays a Registry decision.
- **Revoking deactivates the membership only when nothing else needs it**: if the user has no role left besides the SSO default (`guest`). Operators, OPD admins and hibah operators keep theirs, because `ScopedToOpd` reads it. The user row is never deleted, so `verified_by` on old reports and the audit trail keep pointing at the person.
- The last verifier of an OPD still cannot be revoked (422).

#### `GET /api/v1/staff/aspirations/opds` (deprecated)

Use `GET /api/v1/staff/registry/opds`, which is open to every employee. Kept until the GO panel moves, then removed.

#### `GET /api/v1/staff/aspirations/me` (behind `api.staff.identity`)

Who is signed in to the panel, in one call: `sub`, `nip`, `name`, `email`, `is_petugas`, `roles`, `permissions` (only `aspirations.*`), `opd`, `scope` (`all` | `opd` | `none`), `is_verifier`, and `simas` (jabatan, jenis jabatan, jenis kepegawaian, skpd, unit, `synced_at`, or `null`).

- **`api.staff.identity`, not `api.staff`.** An ASN who signs in to the panel before being proposed as an officer has no `users` row. `api.staff` answers that with a bare 403; here they get 200 with `is_petugas: false`, so the panel can tell them to ask their OPD admin.
- **Menus come from `permissions`, not from token roles.** The panel used to read Keycloak realm roles (`KABID_ROLES`, default `kabid`) while the server checks Spatie roles (`lapor-opd-kabid`). The two could disagree with no error. This endpoint is the server's own answer.
- **`simas` is information, never a gate.** It comes from the registry's SIMAS directory (or Keycloak attributes when fresher), which is still filling up for all ASN. Access never depends on it, so an incomplete directory cannot hold a report up. Only `ok` data is shown.
- **Allow-list, own data only.** `StaffMeController::present()` names every field that leaves; there is no parameter, so no other employee can be read here.
- **The general part is in Registry too**: `GET /api/v1/staff/registry/me` answers OPD membership and SIMAS data for panels other than Lapor GO. The SIMAS data comes from Registry's `SimasSnapshot` in both.

#### Executive dashboard (`GET /api/v1/staff/aspirations/dashboard/{overview,monthly,yearly}`)

Three read-only reports for leadership, answering the "Executive Dashboard API Proposal" (28 Dec 2026) with its definitions corrected to match the SLA rules already in force here.

| Path | Parameter | Content |
|---|---|---|
| `overview` | `days` 1 to 90, default 15 | open backlog now: `summary`, `daily`, `category_trend`, `unresolved_by_opd`, `unresolved_by_category`, `oldest_late` (10) |
| `monthly` | `month` `YYYY-MM`, default this month (WIB) | `summary.current/previous`, `daily`, `sla`, `opd`, `categories`, `villages` |
| `yearly` | `year`, default this year (WIB) | `summary.current/previous`, `months` (12), `category_by_month`, `opd` |

Statuses are database values (`submitted`, `dispatched`, ...); the panel owns the labels. Rules live in `Services/Dashboard/ExecutiveMetrics`, the counting in `PeriodStats`, `OverviewReport` and `PeriodReport` (pure, tested without a database), the queries in `ExecutiveDashboard`.

Decisions that differ from the proposal, and why:

- **The SLA clock stops at `resolution_submitted_at`, not `verified_at`.** The deadline is the OPD's promise; once it sends the work, its clock stops, and the Kabid's review has its own deadline. Using `verified_at` would mark an OPD late because its reviewer was slow. `avg_resolution_hours` is received to submitted; the review is `avg_verification_hours`, separately. Same rule as `scopeOverdue()`.
- **Late has two kinds**, exactly as `scopeOverdue()`: not answered past `response_due_at`, or not submitted past `sla_due_at`. Counts come split in `late_by_kind`. When both apply, it is reported as resolution late, and that deadline is used for `days_late` (rounded up).
- **"Late" in the overview is open backlog only.** Resolved-but-late reports appear as `resolved_late` in the period reports, a separate field, so one word never means two things.
- **`submitted` is its own status, not "Laporan Masuk".** It is a report not yet forwarded to an OPD (flagged by screening, or a category without an OPD) and its clock is running. Reports without an OPD are grouped under `opd_id: null`, name "Belum diteruskan ke PD", instead of being dropped: that is backlog on the county admin's desk.
- **`rejected` is counted but kept out of `resolution_rate`.** Rejecting spam or a misaddressed report is not a failure to handle it.
- **`late_response` sits next to `avg_response_hours`.** The average only sees reports that were answered, so an OPD that never answers would look fast without it.
- **Received and resolved are counted by different dates.** A report received in November and resolved in December counts as received in November and resolved in December. `rating` is averaged over the reports resolved in the period, because a rating is given after resolution.
- **Days, months and years are WIB.** The server and the columns are UTC, so grouping happens in PHP after loading 13 columns, not with `CONVERT_TZ` (which needs MySQL's zone tables and cannot be tested without MySQL). This is cheap at thousands of reports a year; at hundreds of thousands, move it to SQL or a summary table. `received_at` and `verified_at` got indexes for these range filters (migration 2026_12_29).
- **Per-OPD figures use the report's current OPD.** A rerouted report counts at its destination; its SLA clock was never restarted.
- **No "executive" role.** Access is the staff panel's (`api.staff`) and the data is cut by the `ScopedToOpd` global scope: cross-OPD roles (`admin-kabupaten`, `pengawas-sla`, `inspektorat`, `developer`) see every OPD, an OPD officer sees only their own.

#### Evidence caption

`POST .../{code}/evidence` accepts an optional `caption` (string, max 500), stored on the attachment and returned as `caption` by both `StaffAttachmentResource` and `AttachmentResource`. Before this, the panel already sent it and Laravel dropped the unknown field without an error: the officer saw "photo saved" and the sentence was gone.

- **500 characters, not `text`.** It is an explanatory sentence ("Pengaspalan selesai 24 Oktober, sepanjang 40 meter"), not a report. A firm limit lets the panel count down instead of rejecting at submit.
- **It is public on purpose.** A photo of a freshly paved road looks like any road; the officer's sentence is what makes it evidence, and citizens read the timeline. It is treated like the officer's response body, which is also shown as written.
- Blank or whitespace-only captions are stored as `null`.

### App token (behind `api.auth`, nawasara/api)

Manage the OPD admins of Lapor GO (`lapor-opd-admin`) from another application, for the GO panel's super admin page. The caller is an application holding a Nawasara API token, not a signed-in person.

| Method | Path | Scope | Answers |
|---|---|---|---|
| `GET` | `/api/v1/aspirations/opds` | `aspirations.opd-admin.read` | every OPD: `code`, `name`, `admin_count`, `admins[] {nip, name}` |
| `GET` | `/api/v1/aspirations/opds/{code}` | `aspirations.opd-admin.read` | one OPD, same shape |
| `GET` | `/api/v1/aspirations/opds/{code}/employees/{nip}` | `aspirations.opd-admin.read` | the employee per SIMAS: `nip`, `name`, `jabatan`, `jenis_jabatan`, `is_struktural`, `unit`, `synced_at`, `has_account`, `is_admin`, `linked_opd_code` |
| `POST` | `/api/v1/aspirations/opds/{code}/admins/{nip}` | `aspirations.opd-admin.write` | `{nip, name, opd_code, is_admin: true, provisioned}` |
| `DELETE` | `/api/v1/aspirations/opds/{code}/admins/{nip}` | `aspirations.opd-admin.write` | `{nip, name, opd_code, is_admin: false, membership_deactivated}` |

`{code}` is the Registry OPD code, `{nip}` an 18-digit NIP; anything else does not match the route. Errors are `{error, message}`: `opd_not_found` 404, `not_in_opd` 404, `no_kisara_account` 422, `linked_to_other_opd` 409.

- **Read and write are separate scopes**, so a token that only shows the list cannot appoint anyone. Put an IP allow-list on any token holding `write`.
- **Only `lapor-opd-admin`**, written as a constant. The token cannot hand out any other role.
- **Same rules as the OPD admin appointing a verifier**, in one place: `OpdOfficerAssignment`. SIMAS decides the OPD (a NIP from another OPD is 404, the same answer as a NIP that does not exist), the account is provisioned from the Keycloak directory when missing, and someone still linked to another OPD is 409, because a transfer is a Registry decision.
- **An admin is the role AND an active membership in that OPD.** A role without an active membership gives no scope in `MembershipResolver`, so it is not counted; otherwise the list would show an OPD as having an admin who can do nothing.
- **POST is idempotent**; appointing someone who is already admin answers the same 200.
- **Revoking the last admin of an OPD is allowed**, unlike the last verifier: the caller is the central administrator, who can appoint a new one through the same endpoint. Revoking deactivates the membership only when the user has no role left but the SSO default.
- **The actor is the token.** Every change is logged (`aspirations.opd_admin ...`) and written to the activity log with `api_token_id` and `api_token_name`; `api.log` records the request itself.

## Status flow

```
submitted ──► dispatched ──► in_progress ──► awaiting_verification
    │              │                                  │
    │              │                                  ├──► resolved
    └──────────────┴──► rejected                      └──► in_progress
                                                          (Kabid returns it)
```

There is no `scheduled` status. Work waiting on next year's budget is answered in the reply and the report closes. A holding status creates reports that never resolve and appear in nobody's count.

## Working with the code

**Never set `status` directly.** Use `ReportWorkflow`; it enforces the authorisation rules and writes the timeline entry. Assigning the column skips both silently.

```php
$workflow->startWork($report, $officer, 'Sudah kami survei');
$workflow->submitForVerification($report, $officer, $kabid, 'Sudah diperbaiki');
$workflow->approve($report, $kabid);
$workflow->rejectWork($report, $kabid, 'Foto bukti tidak sesuai lokasi');
```

**Never create reports directly.** `ReportSubmission::submit()` is what applies the daily limit, dispatch, SLA stamping and content screening.

**Resources are allow-lists.** Add a column to a resource deliberately, not by switching to `toArray()`. With a deny-list every future column ships by default, including ones that should not.

## Staff panel

The Livewire pages under `nawasara-aspirations/`. They follow the standard Nawasara list-page shape (`AGENTS.md` §1a): one `filter-panel` holding every filter, `search-input` beside it, active-filter chips below, and row actions in a three-dot dropdown.

| Page | What it is for |
|---|---|
| `/dashboard` | Summary figures, trend, top categories, map, attention list |
| `/reports` | The queue: filter by status, category, kecamatan, overdue |
| `/reports/{code}` | One report: photos, handling actions, timeline, feedback |
| `/categories` | Report categories and their target OPD |
| `/settings` | SLA windows and policy |

**The panel is read-and-handle, not a second workflow.** Every status change goes through `ReportWorkflow`, the same object the API uses. That is deliberate: when the panel and the app each own a copy of the rules, the two drift and a report becomes legal to approve in one and not the other.

### What the detail page shows

Three things were held in the database for months without any page rendering them, and staff judged reports without them:

- **Photos.** A pothole the width of a hand and one the width of a car read identically as text. Report photos and evidence photos are shown apart, because mixed together they look alike while meaning opposite things.
- **Timeline.** Sourced from `responses`, which already records every status change. There is no separate history table because here the history and the reply are the same object. Internal notes are shown to staff (they explain why a report stopped moving) and clearly marked, since they never reach the citizen.
- **Citizen feedback.** Rating and "Saya Juga Mengalami". A report five people file is no longer one person's complaint, and that is what separates a pothole in one alley from one on a road a whole kelurahan uses.

A photo whose file has gone missing renders as a broken card rather than being hidden. A report that lost its evidence is something staff need to see, not something to make look like a report that never had any.

### Export

`aspirations.report.export` gates a CSV download of **the current filtered result**, not the whole table. The recap leadership asks for is nearly always "overdue reports in kecamatan X", and downloading everything to filter again in Excel is the work this page already did.

Every cell goes through `Support\CsvCell::escape()`: a value starting with `=`, `+`, `-`, `@`, tab or CR gets a leading single quote, so a citizen title like `=HYPERLINK(...)` opens as text instead of a formula (finding R11).

It streams and chunks, because one export can span tens of thousands of rows, and it writes a UTF-8 BOM. Without it, Excel on Windows guesses the encoding and kecamatan names come out corrupted. The file still downloads and still opens, so nobody notices until staff report the data looks "aneh".

## Scheduled jobs

| Job | Frequency |
|---|---|
| `CheckSlaJob` | hourly |
| `SendSlaRemindersJob` | hourly (`ASPIRATIONS_SLA_REMINDERS_ENABLED`) |
| `CheckVerificationDueJob` | hourly |
| `AutoCloseJob` | daily, 02:00 WIB |
| `GeocodeReportJob` | on demand |

None of them change a report's status. Escalation is attention, not resolution: quietly marking overdue work as done would erase the problem it exists to surface.

### Deadline reminders to OPD officers

Escalation only raises `escalation_level` after the fact. `SendSlaRemindersJob` warns the officers **before** a deadline, which is what actually prevents lateness. A "deadline passed" notice is late by definition; it is still sent, once, but the approaching warning is the one that matters. Three events, each sent exactly once per report (`response_warned_at`, `resolution_warned_at`, `overdue_notified_at`): the response deadline is near, the resolution deadline is near, or either one has passed.

Recipients are the active members of the report's OPD:

| Holds | Receives |
|---|---|
| `aspirations.report.respond` | every event |
| only `aspirations.report.verify` (the Kabid) | "deadline passed" only |

The app team's spec reads "overdue → officer **and their superior**". The verifier is that superior; they do not get the "approaching" warning because they are not the one doing the work, and a warning the recipient cannot act on teaches them to ignore the next one. Admins switch it off on the panel's **Pengaturan** page ("Kabari pemeriksa OPD saat laporan lewat batas waktu"), stored as `aspirations.notify_verifiers_on_overdue` in `nawasara_settings`; the config value below is only the default until someone saves the page. It is a policy call for each Pemkab, not a deploy-time setting.

Configuration (`sla_reminders` in `config/nawasara-aspirations.php`):

| Key | Default | Env |
|---|---|---|
| `enabled` | `true` | `ASPIRATIONS_SLA_REMINDERS_ENABLED` |
| `window_share` | `0.25` | `ASPIRATIONS_SLA_REMINDER_SHARE` |
| `min_window_hours` | `1` (cannot go lower) | `ASPIRATIONS_SLA_REMINDER_MIN_HOURS` |
| `max_window_hours` | `24` | `ASPIRATIONS_SLA_REMINDER_MAX_HOURS` |
| `channels` | `['email']` | — |
| `notify_verifiers_on_overdue` | `true` | `ASPIRATIONS_SLA_REMINDER_NOTIFY_VERIFIERS` (default only; the Pengaturan page overrides it) |

Decisions worth keeping:

- **No duplicate sends, by a stable key, not a cooldown.** The key is (report, deadline), stored as the three marker columns on the report row; `eventsFor()` skips any event whose marker is set and `mark()` sets it after the run. A time-based cooldown would re-send every N hours, and cooldown 0 has flooded another channel in this repo before.
- **The warning window is a quarter of the SLA span, clamped to 1–24 hours** (`SlaReminderPlan`). A fixed "24 hours before" on a 3-hour SLA would warn before the report arrived; "1 hour before" on a 14-day SLA leaves no time to act. The 1-hour floor matches the hourly schedule, since a narrower window can fall between two runs and never fire. Out-of-range config values fall back rather than silently disabling warnings.
- **Telegram goes to a person, never to the shared alert group.** Adding `'telegram'` to `channels` reaches only users with a `telegram_chat_id`; the `users` table has no such column yet, so today it sends nothing extra. The shared group is read by people outside the OPD, and report titles are written by citizens and can contain names and addresses.
- **One email per officer per run**, listing every relevant report of their OPD. Ten emails in an hour teach people to stop reading them.
- **The migration marks reports that were already overdue.** On launch 30 of 34 open reports in production were overdue, many since August. Without that, the first run would have mailed the whole backlog to eight OPDs at once.
- **Flagged reports are skipped.** They have not reached the OPD yet, so officers cannot see them.
- **Citizen titles go through `e()`.** The body is HTML and the title is written by the citizen.

Check what would be sent without sending it: `(new SendSlaRemindersJob(dryRun: true))->handle()` in tinker.

## Permissions

```
aspirations.report.view              aspirations.report.reject
aspirations.report.respond           aspirations.report.reassign
aspirations.report.dispatch          aspirations.report.reveal-identity
aspirations.report.verify            aspirations.report.export
aspirations.category.view            aspirations.dashboard.view
aspirations.category.manage
```

`verify` is separate from `respond` on purpose: one person must not both do the work and approve it.

## Desa and kecamatan

A report's `district_code`, `village` and `village_id` come from its coordinates, checked against the real village boundaries (`Services\BoundaryLocator`), when the report is received.

- **Boundaries, not centroids.** This used to pick the nearest kecamatan centre. Centres are never in the middle of the area they stand for, so a strip several kilometres wide along every border landed in the neighbour: when this was replaced, 7 of 30 production reports sat in the wrong kecamatan (six from Desa Janti, Slahung, recorded as Balong). Do not bring a centroid shortcut back because it looks simpler.
- **Source:** BIG administrative boundaries, update of 13 June 2023, with Kemendagri codes. All 307 village codes and names match the region master exactly. The data is committed as `database/boundaries/ponorogo-villages.json`; the app never calls the source. `database/boundaries/build.php` documents where it came from and rebuilds it, which is only needed when village boundaries change.
- **Simplified to ~3 m** (187k points down to 62k, 6 MB to 1.4 MB). On 20,000 random points, 4 landed in a different village than with the full-detail data, all within a few metres of a border, well under phone GPS error.
- **200 m snap.** A point outside every village but within 200 m of one is placed in it: GPS drift and slivers between simplified borders. Further than that is outside Ponorogo and stays empty, which is more honest than forcing it into the outermost village. Madiun, Trenggalek and Pacitan points are rejected.
- **Existing reports do not fix themselves.** The columns are written once. After any change to the boundaries, run `php artisan aspirations:backfill-districts --force`; it prints every report that moved.

Report routing to an OPD does **not** use the kecamatan; it comes from the category. A wrong kecamatan skews the map, the per-kecamatan statistics and the panel filter, and would misroute reports the day routing to kecamatan offices is added.

## Notes for future work

- **SLA figures in config are placeholders.** The OPD meeting set departments and categories but no deadlines. These are the promise shown to a citizen before they submit, so they need agreeing before launch.
- **Push notifications are not built.** Email works; FCM is one line in `ReportNotifier::channels()` once a Firebase project exists, which needs the final Android package name.
- **Working-day mode only skips weekends.** Public holidays are not handled; the list must exist before any category switches to `uses_working_days`.

## Author

Pringgo J. Saputro, Dinas Komunikasi, Informatika dan Statistik Kabupaten Ponorogo.

## License

MIT
