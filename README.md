# DocuFlow

A secure document tracker with multi-level review, built for **DOST-STII**.
Capstone project — APC IT241, Group 6.

**Project files (SharePoint):** https://asiapacificcollege.sharepoint.com/:f:/s/RRunS/IgAOdc2diKNOR7H_olxV98Q0ARQv2Snh5x7NpUzIQaIh2Qs?e=tf7R9O

---

## Project Scope

This working prototype follows the V8 use case descriptions and the ERD V3
data model:

| Use case | What works |
|---|---|
| **UC-01** Access DocuFlow | Log in, disabled accounts blocked (also mid-session), privacy notice, View Profile, Log Out (with confirmation), 60-minute session timeout |
| **UC-02.1** Manage Documents | My documents, Review queue and All Documents, each with summary numbers; who sees what depends on the role |
| **UC-02.2** Search Documents | Search by reference number, type, description or submitter; filter by status and Date Submitted |
| **UC-02.3** View Document | Details, preview of every link or file, download, and the full history (remarks, revisions, system records) |
| **UC-02.4** Submit Document | Submit 1–5 Google Docs, Sheets or Slides links or 1–5 files, duplicate check, resubmit, Cancel Submission, Mark Changes Completed |
| **UC-02.5** Review Document | Return, Forward, Endorse, Approve, with TAT in working days, overdue marks and reminders |
| **UC-03.1** View Audit Trail | Every recorded action with filters and details; Export to CSV or PDF |
| **UC-03.2** User Accounts | Add Account, Edit, replace the Division Chief (L3) |
| **UC-03.3** Assign User Role | Change Role, and Officer-in-Charge (OIC) periods |
| **UC-03.4** Disable / Reactivate | With the account's waiting documents moved to a replacement or returned |
| **UC-03.5** Holiday Calendar | Non-working days by year, and the working days |
| **UC-03.6 / 03.7** AI Settings | Pending Review, Knowledge Base and Configuration; reviewers can mark their remarks for AI knowledge review |

Not included yet: the AI Assistant itself (AI Settings is ready for it, and
"Turn On" says it cannot be reached) and Generate Report (PDF/Excel).

## Actors

| Actor | Can do |
|---|---|
| **Document Source** | Submit documents; resubmit them after a return; cancel a submission before it is opened; mark changes to linked files as completed |
| **Immediate Supervisor (L1)** | Return, or Forward to a chosen Section Head (L2); submit their own documents (they start at Level 2) |
| **Section Head (L2)** | Return, or Endorse to the Division Chief (L3); submit their own documents (they start at Level 3) |
| **Division Chief (L3)** | Return, or Approve; sees every document that reached Level 3 in All Documents |
| **Super Admin** | Audit Trail, All Documents (each opening is recorded), User Accounts, Holiday Calendar and AI Settings |

## Main rules

- **Reference number** `CODE-YYYY-NNNNN`, from a counter per document type
  and year, given on the first submission and kept through every
  resubmission. A number is never given out twice.
- **Links:** Google Docs, Sheets and Slides links
  (`https://docs.google.com/document|spreadsheets|presentation/d/...`), and
  Google Drive links (`https://drive.google.com/file/d/...` or `open?id=...`)
  to a PDF, DOCX, XLSX or Google file of up to 10 MB. Each link is checked with
  Google Drive when it is submitted: share the file with the DocuFlow account
  as Viewer.
- **First reviewer:** a Document Source's document starts at Level 1 with a
  chosen L1, an L1's at Level 2 with a chosen L2, an L2's at Level 3 with the
  Division Chief. A resubmission goes back to that first level and reviewer.
- **One person, one level:** nobody reviews their own document, and nobody
  reviews the same version at two levels (also after a role change, a
  replacement or as an OIC). If a document can only go to someone who
  already reviewed it, the system returns it to its submitter.
- **TAT** counts working days (Monday to Thursday unless changed in the
  Holiday Calendar) from the day after the document reaches the reviewer,
  skipping holidays, special non-working days and work suspensions. More
  than 5 working days is **Overdue**, marked by the daily check.
- **Officer-in-Charge:** while a reviewer has an OIC, their waiting and new
  documents go to the OIC, except ones the OIC already reviewed at a lower
  level.
- Every change is saved in one database transaction and recorded in the
  audit trail. Nothing is deleted except a removed holiday.

## Database

The tables follow the ERD V3 script (`docs/DocuFlow-ERD-V3-Script.sql`),
column for column: `roles`, `users`, `document_types`, `documents`,
`reference_counters`, `document_versions`, `attachments`,
`review_assignments`, `reviews`, `oic_periods`, `notifications`,
`audit_logs`, `ai_feedback`, `ai_suggestions`, `ai_knowledge`,
`ai_settings`, `holidays` and `working_day_settings`.

The only additions are Laravel's own tables (`sessions`, `cache`,
`cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`) and two
columns on `users`, `password` and `remember_token`, for email and password
login of the demo accounts. They are not business data, so
they are not in the ERD. `php artisan docuflow:erd-check` lists every table
with its columns, types and nullability, to compare with the script.

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | Laravel 13 (PHP 8.3) |
| Frontend | React 19, connected to Laravel with Inertia.js 2 (no separate API) |
| Styling | Tailwind CSS 4 + shadcn/ui, lucide icons |
| Database | MySQL (SQLite works for local development) |
| Document preview | Google Workspace `/preview` embeds and the browser's PDF viewer; Word and Excel files are downloaded |
| PDF export | barryvdh/laravel-dompdf (the Audit Trail export) |
| Hosting | Railway |

## Running it locally

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed   # roles, document types, accounts, holidays and, on a local database, the demo data
npm run dev                        # or: npm run build
php artisan serve
```

Then open http://localhost:8000.

- Uploads are up to 10 MB each and 5 per submission, so PHP must allow it
  (`upload_max_filesize` ≥ 10M, `post_max_size` ≥ 50M). Laragon's PHP does;
  some CLI installs (e.g. Herd Lite) stop at 2 MB.
- The demo documents include Word and Excel files, so PHP needs the `zip`
  extension (in Laragon, remove the `;` before `extension=zip` in php.ini).
- Reset the demo data at any time (this deletes all documents and the audit
  trail): `php artisan db:seed --class=DemoSeeder`
- Tests: `php artisan test`

### Demo accounts

Real accounts use Sign in with Google (the `GOOGLE_*` variables). Email and
password login is only for the demo accounts, while
`DOCUFLOW_DEMO_LOGIN=true`. All passwords are `password`, or
`DOCUFLOW_DEMO_PASSWORD` when it is set. The addresses below keep working even
when an account was given a real one (`DOCUFLOW_*_EMAIL`).

| Email | Role |
|---|---|
| `source@docuflow.test` | Document Source (Raniel Dela Cruz) |
| `l1@docuflow.test` | Immediate Supervisor (L1) (Sofia Padua) |
| `l1b@docuflow.test` | Immediate Supervisor (L1) (Carlo Baracena) |
| `l2@docuflow.test` | Section Head (L2) (Nairb Varona) |
| `l2b@docuflow.test` | Section Head (L2) (Beejay Carpio) |
| `l3@docuflow.test` | Division Chief (L3) (RomeoJr Albeza) |
| `superadmin@docuflow.test` | Super Admin |
| `backupadmin@docuflow.test` | Backup Super Admin (disabled: shows the blocked-login message) |
| `lorna@docuflow.test` | Immediate Supervisor (L1) (Lorna Reyes), with an OIC (demo data) |
| `miguel@docuflow.test` | Section Head (L2) (Miguel Santos), disabled (demo data) |

The demo documents cover every status, an L1's and an L2's own documents,
a resubmission, an overdue review at each level, several PDFs, several
links, a duplicate warning, a cancelled submission and a corrected one. The
admin side has an ended and an open OIC period, a disabled account whose
documents were moved or returned by the system, an added holiday,
working-day changes, and pending and approved AI knowledge entries.

Accounts added in User Accounts have no password: they sign in with Google,
using the email address the Super Admin added.

### The scheduler

- `php artisan docuflow:overdue-reminders` marks which documents are
  overdue, then reminds the reviewer and the submitter (and, at Level 2, the
  Division Chief or their OIC) about every review overdue by more than 5
  working days. It runs every day at 08:00 Philippine time, sends reminders
  only on working days, and never twice for the same document on the same day.
- `php artisan docuflow:preload-holidays {year?}` adds the fixed-date
  regular holidays of a year (next year by default). It runs every December 1.

Laravel's scheduler must run every minute for that:

```bash
php artisan schedule:run      # every minute (cron, or a Railway cron service)
php artisan schedule:work     # or keep this running while developing
```

You can also run the commands by hand at any time.

## Deploying to Railway

- Each deploy runs `php artisan migrate --force`.
- After the first deploy (or a fresh database), seed the roles, document
  types, accounts and holidays: `php artisan db:seed --force`. Add the demo
  data with `php artisan db:seed --class=DemoSeeder --force` (it replaces all
  documents and the audit trail).
- Environment variables: `SESSION_LIFETIME=60`, `DOCUFLOW_GOOGLE_ACCOUNT`
  (the account submitters share Google files with), and `DOCUFLOW_AI_URL`
  (the AI Assistant's address; empty until it exists).
- `storage/app/private` needs a persistent volume, or uploaded files
  disappear on every redeploy.
- Add a cron service that runs `php artisan schedule:run` every minute for
  the overdue check and the holiday preload.
- PHP must accept 10 MB uploads (see above).

## Project Structure

DocuFlow uses the standard Laravel + Inertia layout: Laravel serves every
page and hands the data to a React page component, so the frontend and
backend live in one project rather than two separate apps.

```
app/
  Http/Controllers/          Backend: request handling
    SubmissionController.php       submit, resubmit, cancel, correct, mark changes completed
    ReviewController.php           Return / Forward / Endorse / Approve
    DocumentController.php         lists, All Documents, search, document page, downloads
    NotificationController.php     in-system notifications
    ProfileController.php          View Profile
    AuditTrailController.php       Audit Trail and its export (Super Admin)
    UserAccountController.php      User Accounts, roles, disable/reactivate, OIC (Super Admin)
    HolidayCalendarController.php  Holiday Calendar and working days (Super Admin)
    AiSettingsController.php       AI Settings (Super Admin)
  Http/Middleware/
    NoticeExpiredSession.php       "Your session has expired."
    EnsureAccountIsActive.php      signs out an account disabled mid-session
    EnsureSuperAdmin.php           the admin pages are for the Super Admin only
  Services/                  Backend: business logic
    WorkflowService.php            submit, resubmit, cancel, correct, review decisions
    AssignmentService.php          giving a document to a reviewer; who may review it
    ReferenceNumberService.php     reference numbers from the counters
    ReviewerTransferService.php    moving or returning a reviewer's waiting documents
    DivisionChiefService.php       replacing the Division Chief (L3)
    UserAccountService.php         adding and editing accounts
    AccountStatusService.php       disabling and reactivating accounts
    RoleChangeService.php          changing roles
    OicService.php                 Officer-in-Charge periods
    TatService.php                 TAT in working days
    OverdueService.php             the overdue marks
    OverdueReminderService.php     daily overdue reminders
    HolidayService.php             Holiday Calendar and working days
    AiFeedbackService.php          why a submission has no AI feedback, per review level
    AiSettingsService.php          AI knowledge entries and the AI Assistant settings
    AuditTrailService.php          Audit Trail filters and exports
    DashboardService.php           the summary numbers
    AttachmentService.php          links and uploaded files
    DuplicateCheckService.php      possible duplicates, "nothing changed"
    NotificationService.php        notifications
    AuditService.php               the audit trail
  Console/Commands/          docuflow:overdue-reminders, docuflow:preload-holidays, docuflow:erd-check
  Models/                    one per ERD table
config/docuflow.php        the DocuFlow Google account, the AI Assistant's address
database/
  migrations/              one migration per ERD table
  seeders/                 roles, document types, working days, AI settings, accounts, holidays, demo data
routes/
  web.php                  every URL in the app
  console.php              the daily and yearly schedule
resources/
  js/                      Frontend (React)
    Pages/                   one component per screen (Documents/, Reviews/, Admin/, Profile/, Auth/)
    Components/              shared pieces (tables, preview, review panel, summary tiles)
    Components/ui/           design-system primitives (button, input, card, ...)
    Layouts/                 sidebar layout and login layout
  css/app.css              design tokens (colors) and Tailwind
  views/app.blade.php      the single HTML shell the React app mounts into
  views/pdf/               the Audit Trail PDF export
tests/Feature/             automated tests (php artisan test)
docs/                      course deliverables (ERD script, diagrams, meeting minutes, reports)
```
