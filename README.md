# DocuFlow

A secure document tracker with multi-level review, built for **DOST-STII**.
Capstone project — APC IT241, Group 6.

**Project files (SharePoint):** https://asiapacificcollege.sharepoint.com/:f:/s/RRunS/IgAOdc2diKNOR7H_olxV98Q0ARQv2Snh5x7NpUzIQaIh2Qs?e=tf7R9O

---

## Project Scope

This working prototype follows the V8 use case descriptions:

| Use case | What works |
|---|---|
| **UC-01** Access DocuFlow | Log in, disabled accounts blocked, privacy notice, View Profile, Log Out (with confirmation), 60-minute session timeout |
| **UC-02.1** Manage Documents | My documents, Review queue and All Documents, each with summary numbers; who sees what depends on the role |
| **UC-02.2** Search Documents | Search by reference number, type, description or submitter; filter by status and Date Submitted |
| **UC-02.3** View Document | Details, preview of every link or file, download, and the full history (remarks, revisions, system records) |
| **UC-02.4** Submit Document | Submit 1–5 Google Workspace links or 1–5 files, duplicate check, resubmit, Cancel Submission, Mark Changes Completed |
| **UC-02.5** Review Document | Return, Forward, Endorse, Approve, with TAT in working days and overdue reminders |

Not included yet: Sign in with Google, sending email (notifications are
in-system; the ones meant to be emailed are already marked), AI features,
Generate Report (PDF/Excel), and the admin pages (audit trail, user accounts,
holiday calendar, settings). The audit log, holidays and settings are
already recorded and used; only their admin pages are missing.

## Actors

| Actor | Can do |
|---|---|
| **Document Source** | Submit documents; resubmit them after a return; cancel a submission before it is opened; mark changes to linked files as completed |
| **Immediate Supervisor (L1)** | Return, or Forward to a chosen Section Head (L2); submit their own documents (they start at Level 2) |
| **Section Head (L2)** | Return, or Endorse to the Division Chief (L3); submit their own documents (they start at Level 3) |
| **Division Chief (L3)** | Return, or Approve; sees every document that reached Level 3 in All Documents |
| **Super Admin** | Sees every document in All Documents (each opening is recorded) |

## Main rules

- **Reference number** `DOCTYPE-YYYY-NNNNN`, given on the first submission and
  kept through every resubmission. A number given up (the type changed after
  a cancellation) is never given out again.
- **First reviewer:** a Document Source's document starts at Level 1 with a
  chosen L1, an L1's at Level 2 with a chosen L2, an L2's at Level 3 with the
  Division Chief. A resubmission goes back to that first level and reviewer.
- **TAT** counts working days (Monday to Thursday by default) from the day
  after the document reaches the reviewer, skipping holidays, special
  non-working days and work suspensions. More than 5 working days is
  **Overdue**.
- **Self-Review Restriction:** nobody reviews their own document.
- Every submission and review is saved in one database transaction, and
  recorded in the audit log.

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | Laravel 13 (PHP 8.3) |
| Frontend | React 19, connected to Laravel with Inertia.js 2 (no separate API) |
| Styling | Tailwind CSS 4 + shadcn/ui, lucide icons |
| Database | MySQL (SQLite works for local development) |
| Document preview | Google Workspace `/preview` embeds and the browser's PDF viewer; Word and Excel files are downloaded |
| Hosting | Railway |

## Running it locally

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed   # accounts, holidays and, on a local database, the demo documents
npm run dev                        # or: npm run build
php artisan serve
```

Then open http://localhost:8000.

- Uploads are up to 10 MB each and 5 per submission, so PHP must allow it
  (`upload_max_filesize` ≥ 10M, `post_max_size` ≥ 50M). Laragon's PHP does;
  some CLI installs (e.g. Herd Lite) stop at 2 MB.
- The demo documents include Word and Excel files, so PHP needs the `zip`
  extension (in Laragon, remove the `;` before `extension=zip` in php.ini).
- Reset the demo documents at any time (this deletes all documents):
  `php artisan db:seed --class=DemoSeeder`
- Tests: `php artisan test`

### Demo accounts

All passwords are `password`.

| Email | Role |
|---|---|
| `source@docuflow.test` | Document Source (Raniel Dela Cruz) |
| `l1@docuflow.test` | Immediate Supervisor (L1) (Sofia Padua) |
| `l1b@docuflow.test` | Immediate Supervisor (L1) (Carlo Baracena) |
| `l2@docuflow.test` | Section Head (L2) (Nairb Varona) |
| `l2b@docuflow.test` | Section Head (L2) (Beejay Carpio) |
| `l3@docuflow.test` | Division Chief (L3) (RomeoJr Albeza) |
| `superadmin@docuflow.test` | Primary Super Admin |
| `backupadmin@docuflow.test` | Backup Super Admin (disabled: shows the blocked-login message) |

The demo documents cover every status, an L1's and an L2's own documents,
a resubmission, an overdue review at each level, several PDFs, several
links, a duplicate warning and a cancelled submission.

### Overdue reminders (the scheduler)

`php artisan docuflow:overdue-reminders` reminds the reviewer and the
submitter (and the Division Chief at Level 2) about every review overdue by
more than 5 working days. It runs every day at 08:00 Philippine time, only
on working days, and never sends anyone two reminders for the same document
on the same day. Laravel's scheduler must run every minute for that:

```bash
php artisan schedule:run      # every minute (cron, or a Railway cron service)
php artisan schedule:work     # or keep this running while developing
```

You can also run the command by hand at any time.

## Deploying to Railway

- Each deploy runs `php artisan migrate --force`.
- After the first deploy (or a fresh database), seed the accounts and
  holidays: `php artisan db:seed --force`. Add the demo documents with
  `php artisan db:seed --class=DemoSeeder --force` (it replaces all documents).
- Environment variables: `SESSION_LIFETIME=60`, and
  `DOCUFLOW_GOOGLE_ACCOUNT` (the account submitters share Google files with).
- `storage/app/private` needs a persistent volume, or uploaded files
  disappear on every redeploy.
- Add a cron service that runs `php artisan schedule:run` every minute for
  the overdue reminders.
- PHP must accept 10 MB uploads (see above).

## Project Structure

DocuFlow uses the standard Laravel + Inertia layout: Laravel serves every
page and hands the data to a React page component, so the frontend and
backend live in one project rather than two separate apps.

```
app/
  Http/Controllers/          Backend: request handling
    SubmissionController.php     submit, resubmit, cancel, correct, mark changes completed
    ReviewController.php         Return / Forward / Endorse / Approve
    DocumentController.php       lists, All Documents, search, document page, downloads
    NotificationController.php   in-system notifications
    ProfileController.php        View Profile
  Http/Middleware/
    NoticeExpiredSession.php     "Your session has expired."
  Services/                  Backend: business logic
    WorkflowService.php          routing between levels, reference numbers, cancelling
    TatService.php               TAT in working days, the Overdue check
    DashboardService.php         the summary numbers
    AttachmentService.php        links and uploaded files
    DuplicateCheckService.php    possible duplicates, "nothing changed"
    NotificationService.php      in-system notifications
    AuditService.php             the audit log
    OverdueReminderService.php   daily overdue reminders
  Console/Commands/          docuflow:overdue-reminders
  Models/                    User, Document, DocumentRevision, Attachment, Review,
                             Notification, AuditLog, Holiday, Setting
config/docuflow.php        the DocuFlow Google account
database/
  migrations/              database tables
  seeders/                 accounts, holidays, demo documents
routes/
  web.php                  every URL in the app
  console.php              the daily schedule
resources/
  js/                      Frontend (React)
    Pages/                   one component per screen (Documents/, Reviews/, Profile/, Auth/)
    Components/              shared pieces (tables, preview, review panel, summary tiles)
    Components/ui/           design-system primitives (button, input, card, ...)
    Layouts/                 sidebar layout and login layout
  css/app.css              design tokens (colors) and Tailwind
  views/app.blade.php      the single HTML shell the React app mounts into
tests/Feature/             automated tests (php artisan test)
docs/                      course deliverables (diagrams, meeting minutes, reports)
```
