# Meeting Room Reservation System

A PHP and MariaDB portfolio project by [Mirza Affandi bin Majuri](https://github.com/kemijaan). The interface is in Bahasa Melayu. This demo uses sample rooms, fictional test fixtures, and locally generated administrator credentials.

## Features

- Browse occupied room times in month, week, or day views and filter by room.
- Submit a reservation with multiple sessions and an optional attachment. Use **Semak Status** to look up the date, room, session times, and status by applicant email.
- Review applications and manage reservations in the administrator workspace. Inspect reservation history, private attachments, account changes, and the activity log.
- Enforce reservation availability with database transactions and room-level locking. Keep administrator sessions, form submissions, and private downloads behind the appropriate controls.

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
