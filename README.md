# Meeting Room Reservation System — V2

> From paper-based applications to a maintainable digital reservation system.

![PHP](https://img.shields.io/badge/PHP-8-777BB4?logo=php&logoColor=white) ![MariaDB](https://img.shields.io/badge/MariaDB-InnoDB-003545?logo=mariadb) ![JavaScript](https://img.shields.io/badge/JavaScript-Vanilla-F7DF1E?logo=javascript&logoColor=black) ![Interface](https://img.shields.io/badge/Interface-Bahasa_Melayu-176B52)

A meeting room reservation system originally developed during my Computer Science diploma internship at the Integrated Regional Samarahan Development Agency (IRSDA), Sarawak, Malaysia. Version 2 revisits the original application with an emphasis on readable source code, reliable reservation management and a more intuitive user experience.

**Developer:** [Mirza Affandi bin Majuri](https://github.com/kemijaan)

This public repository is a portfolio demonstration using sample rooms, fictional test fixtures and locally generated administrator credentials. It does not contain the agency's live reservation data.

## The story behind this project

### Where it started

This system was my mandatory main internship assignment. My industrial supervisor provided the requirements, but because the agency primarily specializes in administration and regional development rather than software engineering, I did not have an in-house technical mentor. I had to figure out how to turn those requirements into a functioning application independently.

During my internship, I observed that applicants had to complete physical forms and submit them to IRSDA for processing. The forms were then physically archived in a storage room. I saw an opportunity to digitize that workflow and make reservation information easier to manage and retrieve.

V1 was developed over a six-month internship alongside other responsibilities, including graphic design, documentation and photography. The original system was deployed and used by IRSDA, receiving approximately **17 actual reservation requests from agencies** seeking to use its meeting rooms. Seeing a project I built being used outside an academic environment was a meaningful milestone for me.

### Why I returned to it

After my internship, I felt that V1 was functional but unfinished in terms of engineering quality. The code was difficult to navigate, and the interface felt chaotic. Even inspecting my own database was not as intuitive as I wanted it to be.

I returned to the project voluntarily because I wanted to improve what I had already contributed, rather than leave it at the minimum required for my assignment. My priorities for V2 were source-code readability, database clarity and an interface that people could use without unnecessary friction. I chose to address the backend and data integrity first, then redesign the UI.

What I am most proud of is not simply completing an internship assignment, but building something that has a practical contribution beyond the classroom. I hope the same approach can benefit other organizations with similar needs.

## V1 → V2

| Area | V1 | V2 |
| --- | --- | --- |
| Architecture | Procedural PHP scripts | Separated HTTP handlers, services, repositories and views |
| Database | Mixed naming conventions | Standardized English schema and six inspection views |
| Reservation logic | Repeated availability checks | Centralized validation and transaction-safe room locking |
| Administration | Basic approval and deletion | Equal administrator accounts, full reservation editing and audit history |
| Historical records | Permanent reservation deletion | Recoverable soft deletion and attachment history |
| Applicant details | Shared applicant records | Reservation-specific snapshots |
| Interface | Traditional form and calendar | Responsive calendar and guided reservation workflow |
| Testing | No dedicated automated suite | Regression, concurrency, migration and browser checks |
| Deployment | Manual setup | Local launcher and allowlisted release builder |

## Features

**Public applicants** can browse occupied room times in month, week or day views, filter by room, submit reservations with multiple sessions and an optional attachment, and check the status of their requests through **Semak Status** without creating an account.

**Administrators** have equal authority and individual credentials. They can create, approve, reject, edit, cancel, reopen, soft-delete and restore reservations, manage administrator accounts, access authorized attachments, and inspect paginated reservation and activity history.

The system is intentionally designed for a small office: predefined meeting rooms, no administrative hierarchy and no applicant account management.

## Technology stack

| Layer | Technology |
| --- | --- |
| Backend | Plain PHP 8, mysqli |
| Database | MariaDB / MySQL-compatible InnoDB |
| Frontend | Server-rendered PHP, HTML, CSS, vanilla JavaScript |
| Development | PowerShell local launcher |
| Testing | PHP integration and regression tests, browser checks with Node.js and Microsoft Edge |
| Version control | Git |

## System architecture

```mermaid
flowchart TD
    A[Public applicants] --> C[Public web entry point]
    B[Administrators] --> C
    C --> D[HTTP controllers and authorization]
    D --> E[Application services and validation]
    E --> F[Repositories]
    F --> G[(InnoDB database)]
    E --> H[Private attachment storage]
    D --> I[Server-rendered views]
```

## Engineering challenges and solutions

- **Double bookings:** Every operation affecting approved occupancy uses a room-scoped transaction. Availability is checked against current approved, non-deleted reservations before committing changes.
- **Concurrent edits:** Reservation versions detect stale changes, preventing one administrator from silently overwriting another's work.
- **Historical accuracy:** Applicant snapshots allow corrections to individual reservations without changing unrelated records. Versioned migrations are designed to preserve existing IDs, relationships, statuses and timestamps.
- **Database inspectability:** Six read-only SQL inspection views expose meaningful reservation information without requiring maintainers to manually join tables.
- **Accountability and recovery:** Administrative mutations and their audit entries commit together; soft deletion retains recoverable records.

## Database design

The core relationships are shown below. Supporting authentication, migration and attachment history tables are omitted for clarity.

```mermaid
erDiagram
    APPLICANTS ||--o{ RESERVATIONS : associated_with
    ROOMS ||--o{ RESERVATIONS : hosts
    RESERVATIONS ||--o{ RESERVATION_SESSIONS : contains
    RESERVATIONS ||--o{ RESERVATION_ATTACHMENT_HISTORY : retains
    ADMIN_ACCOUNTS ||--o{ AUDIT_LOGS : performs
```

Reservation status is stored in English as `pending`, `approved`, `rejected` or `cancelled`, with Bahasa Melayu labels in the interface. Soft deletion is independent of status. Only approved, non-deleted reservations occupy rooms.

Inspection views: `v_all_reservations`, `v_pending_reservations`, `v_approved_reservations`, `v_rejected_reservations`, `v_cancelled_reservations`, and `v_deleted_reservations`. Each returns one row per reservation. See the [schema](database/schema.sql) and [migrations](database/migrations/).

## Development approach and AI disclosure

I developed the original V1 application during my internship, which provided the functional foundation and real-world context for V2. For the modernization, I used ChatGPT to refine requirements, discuss architecture and evaluate implementation decisions, and Codex to assist with code implementation, refactoring and automated testing. I directed the scope, established priorities and reviewed the resulting user experience. This README was also written with AI assistance based on my own account of the project.

## Run locally on Windows

Use PowerShell and PHP 8 with `mysqli`, `fileinfo`, and `curl`. Enable `zip` for DOCX support and the full test suite. The launcher looks for PHP and MariaDB under `C:\xampp` by default. Pass `-PhpExecutable` and `-MariaDbBin` if they are installed elsewhere.

From the repository root, run:

```powershell
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File .\start-dev.ps1 -Port 8090
```

Open [http://127.0.0.1:8090/](http://127.0.0.1:8090/). The launcher starts PHP and a dedicated MariaDB instance on loopback and creates two sample rooms. On first launch, the terminal prints the generated password for `admin@example.test`. Keep that password private. Use **Log masuk pentadbir** to sign in. Subsequent launches reuse the data under `.local/development/`. Press Ctrl+C to stop the launcher.

## Verify the project

```powershell
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File .\tests\run.ps1
```

The PHP suite uses a disposable database with fictional records. It covers legacy migrations, authentication, reservation workflows, concurrency, and attachment privacy. For desktop and mobile browser checks, install Node.js and Microsoft Edge, then run:

```powershell
npm.cmd ci --prefix tests/browser
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File .\start-dev.ps1 -BrowserTest
```

The browser run prints the local screenshot path on success.

## Project layout

| Directory | Contents |
| --- | --- |
| `public/` | Web entry point, CSS, and JavaScript |
| `app/` | Request handlers, services, and data access |
| `views/` | Public and administrator templates |
| `database/` | Schema, versioned migrations, and example reporting grants |
| `bin/` | Database migration and first administrator commands |
| `tests/` | Regression checks and fictional fixtures |

The local launcher is for development. For a hosted deployment, serve `public/` as the document root over HTTPS. Keep the database credentials and writable attachment storage outside the document root. See [`.env.example`](.env.example), [`deployment/php.ini.example`](deployment/php.ini.example), and the allowlisted [`tools/build-release.ps1`](tools/build-release.ps1) release builder. Keep local databases, backups, credentials, and uploads out of the Git repository.

## Security, migration and deployment notes

- Public calendar data is restricted to room information and occupied intervals. The email-based status lookup is not identity verification; it exposes only limited scheduling and status information and should be evaluated against the deployment's privacy requirements.
- Administrative routes use authentication, authorization, CSRF protection and parameterized queries. Attachments are served through authorized downloads from private storage.
- The migration command defaults to read-only preflight: `php bin/migrate.php --preflight`. Apply migrations only after authorized backups and successful rehearsal against an isolated copy of the actual deployment database.
- Use a maintained PHP and database runtime for production. The historical local verification environment was PHP 8.0.30 and MariaDB 10.4.32; those branches are no longer upstream-supported.
- V1 was deployed at IRSDA. V2 is a modernization intended for deployment; compatibility with the actual production data, attachments and hosting configuration must be verified before cutover. Do not treat fixture-based migration tests as proof of successful production migration.

<!-- Replace these comments with actual screenshots using fictional demo data, for example:
![Public calendar](docs/screenshots/public-calendar.png)
![Reservation form](docs/screenshots/reservation-form.png)
![Administrator workspace](docs/screenshots/admin-dashboard.png)
-->

## Author

**Mirza Affandi bin Majuri** — Computer Science diploma graduate, Sarawak, Malaysia.

[GitHub — kemijaan](https://github.com/kemijaan)

