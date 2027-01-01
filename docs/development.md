<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
# IRon Table — Development and deployment guide

This guide uses ASD-STE100 Simplified Technical English. It tells you how to build and start IRon Table with Docker.

## 1. Requirements

- A computer with Docker Engine 24 or later and Docker Compose v2.
- Git.
- No PHP, Composer or Node.js on the computer. All build steps run in containers.

## 2. Repository layout

| Path | Contents |
| --- | --- |
| `src/` | The Laravel application (PHP code, views, tests, Composer and npm files) |
| `compose.yaml` | The Docker Compose deployment: services, volumes and profiles |
| `docker/Dockerfile` | The one image for the four roles: `app`, `reverb`, `worker` and `scheduler` |
| `docker/entrypoint.sh` | Starts the role that the container receives |
| `docker/Caddyfile` | Web server: the PHP app and the live-update path `/app/*` on one port |
| `docker/php/iron-table.ini` | PHP settings for production |
| `.env.example` | All settings, with comments. Copy it to `.env`. |
| `scripts/setup.sh`, `scripts/setup.ps1` | Makes `.env` with random secrets (first start). `setup.ps1` is for Windows (PowerShell). |
| `scripts/backup.sh`, `scripts/restore.sh` | Back up and restore the database and uploaded files |
| `scripts/check.sh` | Checks a running installation through `APP_URL` (read-only) |

The `.sh` scripts run on Linux, macOS and, on Windows, in Git Bash (from Git for Windows).
| `.github/` | CI workflows, CI check scripts (`.github/ci/`), Dependabot, security policy |
| `docs/` | Design specification and guides |

## 3. First start

1. Run `./scripts/setup.sh`. On Windows, run `powershell -ExecutionPolicy Bypass -File scripts\setup.ps1`. It makes `.env` with new random secrets. It does not change an `.env` that exists.
2. Optional: change other settings in `.env`, for example `APP_URL`.
3. Start the services: `docker compose up -d`. The first start builds the image.
4. Wait until all services show `healthy`: `docker compose ps`.
5. Run `./scripts/check.sh`. It checks the services, the security headers, the live updates and, for an `https://` address, the certificate, the redirect and the login cookie. Correct each `FAIL` line.
6. Open `APP_URL` in a browser. The default is http://localhost:8080.

## 4. Daily commands

| Task | Command |
| --- | --- |
| Start | `docker compose up -d` |
| Stop | `docker compose down` |
| Show logs | `docker compose logs -f` |
| Run an Artisan command | `docker compose exec app php artisan <command>` |
| Start with HTTPS (section 8) | `docker compose --profile https up -d` |
| Start with Redis | `docker compose --profile redis up -d` |
| Start with local AI | `docker compose --profile ai up -d` |
| Rebuild after a code change | `docker compose build && docker compose up -d` |

## 5. Change dependencies

1. Open GitHub > Actions > **Update dependencies** > Run workflow.
2. Select `composer` or `npm`. Type the arguments, for example `require vendor/package:^1.2`.
3. Type a new branch name. The workflow pushes the changed lock files to it.
4. Open a pull request from that branch. CI tests it.

## 6. Data

- The database is in the volume `pgdata`.
- Uploaded files are in the volume `storage`.
- `docker compose down` keeps the volumes. `docker compose down -v` deletes them and all data.
- `./scripts/backup.sh` writes one file to `backups/` with the database and the uploaded files.
- `./scripts/restore.sh backups/<file>.tar` replaces all data with the backup. It asks first.
- A backup does not contain `.env`. Keep a safe copy of `APP_KEY`. The restore needs the same `APP_KEY`.
- **Retention** (spec SEC-07): set `RETENTION_DAYS` in `.env` to the period of your records policy, then run `docker compose up -d`. Each day at 03:00 (UTC) the `scheduler` service deletes each exercise that ended more than that many days ago (or that did not change for that many days, if its session never ended). It deletes the records, guest accounts, pictures and report files of the exercise. The audit log keeps its events. `0` (the default) keeps all exercises. Download the evidence package of an exercise and the POA&M before its period ends: the deletion also removes its corrective actions, open or completed. To run the deletion now: `docker compose exec app php artisan iron-table:retention`.

## 7. First administrator and users

- `scripts/setup.sh` writes `INITIAL_ADMIN_EMAIL` and a random `INITIAL_ADMIN_PASSWORD` to `.env`.
- On the first start, the app container makes this account. It does this only when no user exists.
- After the first login, remove `INITIAL_ADMIN_PASSWORD` from `.env`.
- The account has the Administrator role. Log in at `APP_URL/login`, then turn on two-factor authentication in **Account**.
- Administrators and moderators must turn on two-factor authentication. Until they do, the application shows only the **Account** page.
- To add a user, open **Users**, type the name, email and role, and select **Add the user**. Give the setup link to the user. The link lets the user choose a password and works for 60 minutes. To make a new link, select **New setup link**.

### IR plan

- Moderators and administrators upload the IR plan in **IR plan** > **Upload a plan** (PDF, DOCX or Markdown; 20 MB maximum).
- IRon Table splits the plan into numbered sections. Check the sections and correct the ones that are wrong.
- Every logged-in user can read and search the plan. Each upload is a new version.
- A scanned PDF (pictures of pages, no text) is read with text recognition (Tesseract OCR, English). This takes about 5 seconds for each page, with a maximum of 100 pages. OCR makes mistakes, so check the text with care. If you have the original document, export it as PDF or DOCX instead.
- If IRon Table cannot read a file, the reason is in the log: `docker compose logs app`.

### Scenarios

- Only moderators and administrators see scenarios. Participants must not see the injects before the session.
- A scenario is one YAML file. The format is in the design specification, section 6. The example is `src/resources/scenarios/phish-to-mailbox-rule.yaml` (also in **Scenarios** > **Import a scenario**).
- Before you check a scenario, prepare the current IR plan:
  1. Open **IR plan**, then **Organization profile**. Type the values that scenarios use, for example the name of the CISO.
  2. On each section that a scenario expects, select **Correct this section** and type the plan concept, for example `severity_table`. With AI, select **Give plan concepts with AI** to do this for all sections without a concept.
- A new plan version keeps the profile and the plan concepts of the version before it.
- The scenario page shows the consistency check. Correct all errors with **Edit the YAML**. To keep the old version, change `meta.version` and import the file again.

### Exercises

1. Open **Exercises** > **Prepare an exercise**. Select a scenario that passes the consistency check. The exercise keeps a copy of the scenario and of the current IR plan version.
2. Add the participants. Give each one an exercise role (participant, scribe or observer) and a plan role, for example CISO.
   - **Guests** (people without an account): select **Turn guest access on**. Give the guests the session code and the join link (`/join`). A guest types the code and a name, and becomes a participant of this exercise only. A guest sees only the live screen. Set the plan role of each guest in the participant list. The code stops working, and guests are logged out, when the session ends. Select **Turn guest access off** to stop new guests at any time.
3. Open **Control**. Select **Start the session**.
4. Release the injects. The timeline marks the suggested next inject. You can release any inject, for example a branch.
5. Participants open **Live screen**. They see the injects and the artifacts, and send responses that cite plan sections.
6. Select **STOP** if a real event needs attention. Select **Resume** to continue, or **End the session**.

During the session:

- **Write a new inject** releases an inject that you write for an unexpected response.
- **Plan coverage** shows the expected plan concepts of the current inject that the responses cite (used), the ones that they do not cite (missed), and the responses without plan coverage.
- **Only for**: an inject with an audience (for example `audience: [CISO, Legal]` in the scenario, or "Only for" on a new inject) is visible only to those plan roles or exercise roles. Moderators and scribes see all injects.
- **Timer**: an inject with `timer: 10` (minutes) shows a countdown to the participants.
- **Shared display**: open it on a projector or a large screen for in-room groups. It shows the newest inject for everybody, its artifacts and the simulated clock, and never notes, responses or the rubric.
- At the start, each participant confirms the plan role. The console shows who has not confirmed.
- **Notes and logs**: write moderator notes (only moderators see them) and parking-lot topics for the debrief. Scribes write the communication, action and validation logs on their live screen. Each entry gets the real time and the simulated time.

Screens update immediately through the live connection. If the connection drops, they update every 30 seconds.

### Debrief (Review)

Open **Exercises** > **Review** (moderators only).

- **Rubric**: mark each item as met, partly met or not met. Met gives all points, partly met half. To give other points, write a reason. The score shows by IR phase (the `phase` of the inject) and in total.
- **Objectives**: give each objective an HSEEP rating. A rating needs a justification. Under each objective, the screen shows its plan sections and if a response cited them. The AAR shows them too. To link an objective to plan sections, write it in the scenario as a block: `text:` and `plan:` with a list of plan concepts (see the example scenario).
- **Plan coverage**: the plan sections that were expected and cited (used), expected and not cited (missed), cited and not expected (extra), and the responses without plan coverage.
- **Parking lot**: the topics from the session.
- **Findings**: record strengths, weaknesses and plan gaps. A corrective action needs an owner and a due date. An action is overdue from the day after its due date. Overdue actions are marked. After a later exercise tests the action again, select that exercise in **Re-tested in** and select **Save**.
- **Actions** (in the main menu): see the open corrective actions of all exercises. Select **Download the POA&M (CSV)** to get the open and the completed actions as rows for your plan of action and milestones. The file has one row for each action: ID, weakness, control, corrective action, owner, date found, due date, status, exercise, documents to update and the exercise that tested the action again.

### After-action report and evidence

1. Open **Review** > **After-action report**. Select the TLP label. Write the scenario summary and the phase review. The other parts come from the exercise records.
2. End the session. Then select **Make version 1 final**. Your name and the date are the approval.
3. A final version never changes. Download the **AAR (PDF)** or the **Evidence package (ZIP)**: the AAR and the logs as PDF, the logs as CSV, the scenario, the NIST SP 800-171 3.6 mapping, and `manifest.json` and `SHA256SUMS` with the SHA-256 hash of each file.
4. To change a final report, select **Start version 2**.

Framework mappings are data files in `src/resources/mappings/`. Add a file to map the evidence to another framework.

### AI assistance (optional)

- The AI reads the current IR plan and designs one incident. It follows the incident from the first sign to the lessons learned.
- The AI works in small steps: the storyline and the facts, then one inject text, one artifact or one rubric at a time. Write the injects in order. Moderators check each step.
- The storyline and the inject notes are for moderators only. Participants do not see them.
- The application works without AI. AI is off by default.
- The AI reads the text of the IR plan. It never gets the values of the organization profile: it uses placeholders such as `{{org.role.ciso.name}}`.
- With the local provider (Ollama), the IR plan stays on the server.

Claude (Anthropic) is the default provider for text and pictures. To use it:

1. Create an API key in the Claude Console (https://platform.claude.com). A claude.ai or Claude Code subscription login cannot be used: Anthropic does not allow other applications to use it. Claude Max, Ultra and Team plans include monthly API credits that you can claim on claude.ai for the Console.
2. In `.env`, set `AI_ENABLED=true` and `AI_API_KEY=<your key>`. The default model is `claude-opus-5-6`. It needs 30-day data retention. If your organization has zero data retention, set `AI_MODEL=claude-opus-5-5`.
3. Run `docker compose up -d`. The scenario text, the IR plan text and the picture prompts go to Anthropic. The organization profile values do not.

To use the local AI (nothing leaves the server):

1. In `.env`, set `AI_ENABLED=true` and `AI_PROVIDER=ollama`.
2. Start with the AI service: `docker compose --profile ai up -d`.
3. Download the model one time: `docker compose exec ollama ollama pull qwen2.5:1.5b`.
4. Open **Scenarios** > **Draft with AI**.

To use DeepSeek or another OpenAI-compatible service, set `AI_PROVIDER=openai_compatible`, `AI_BASE_URL`, `AI_API_KEY` and `AI_MODEL` in `.env` (examples are in `.env.example`). Then run `docker compose up -d`. The scenario text goes to that company.

To test the AI settings, run `docker compose exec app php artisan iron-table:ai-check`. It writes one small test draft with all AI steps and shows the time of each step. If an image provider is set, it also makes one picture. It saves nothing. A picture from openference.com costs money. The workflow **AI** (`.github/workflows/ai.yml`) runs this check weekly with the local model.

Do not use DeepSeek if your organization handles Controlled Unclassified Information (CUI) or export-controlled data. DeepSeek processes data in China.

### AI pictures (optional)

Each picture artifact has an AI prompt, for example "an office door propped open with a chair at night". The image service makes the picture. The moderator chooses it, or uploads a picture instead.

With the default `AI_IMAGE_PROVIDER=anthropic`, Claude draws each picture as an illustration (SVG), and the app turns it into a PNG file. It is not a photo. A drawing takes about 1 to 3 minutes. If `AI_ENABLED=true` and `AI_PROVIDER=anthropic`, the pictures use `AI_API_KEY` (or set `AI_IMAGE_API_KEY`). Without a key, pictures are off. Only the PNG file is kept, so no SVG code reaches a browser.

To use the local image model (nothing leaves the server):

1. In `.env`, set `AI_IMAGE_PROVIDER=local`.
2. Start: `docker compose --profile images up -d`. The first start builds the image server for this CPU (about 20 minutes; `AI_IMAGE_BUILD_JOBS` compile jobs) and downloads the model files (about 5.2 GB). The download checks the SHA-256 of each file.
3. The model needs about 8 GB of memory. A picture takes about 5 to 10 minutes on a CPU. The queue worker makes it, so you can continue to work.

To use openference.com, set `AI_IMAGE_PROVIDER=openference`, `AI_IMAGE_API_KEY` and `AI_IMAGE_MODEL` (an image model from openference.com/models). The picture prompt goes to openference.com. Its website does not say who runs the service or how long it keeps data.

To use a service with the OpenAI images endpoint (for example OpenAI), set `AI_IMAGE_PROVIDER=openai_compatible`, `AI_IMAGE_API_KEY` and `AI_IMAGE_MODEL`. An empty `AI_IMAGE_BASE_URL` uses `https://api.openai.com/v1`. The picture prompt goes to that service.

DeepSeek does not make pictures. The text AI writes the picture prompt from the scenario facts (**Add a picture prompt with AI**).

A scenario with pictures downloads as a ZIP file: `scenario.yaml` and the folder `images/`. Import the ZIP file to restore it.

## 8. Security defaults

- The ports listen on `127.0.0.1` only. Set `APP_BIND` to change this.
- The containers run as a non-root user (UID 10001) with `no-new-privileges`.
- The file system of the application containers is read-only. They can write only to the volume `storage` and to folders in memory (`/tmp` and the caches).
- `APP_DEBUG` is `false`. Do not set it to `true` on a server that other people can reach.
- The containers send no telemetry.
- A new password ends all other sessions of the user. The link in a password reset email uses `APP_URL`, so set `APP_URL` to the address that people use.
- The web server sends security headers: a Content Security Policy (scripts, styles and data from this server only, no frames), `X-Content-Type-Options`, `X-Frame-Options` and `Referrer-Policy`. CI checks them.

### HTTPS

Without HTTPS, passwords go over the network as plain text. Use HTTPS when people connect from other computers.

For automatic certificates (Let's Encrypt), you need a host name with a public DNS record, and open ports 80 and 443:

1. In `.env`, set `APP_URL=https://<your host name>`, `TRUSTED_PROXIES=*` and `COMPOSE_PROFILES=https`. Keep `APP_BIND=127.0.0.1`.
2. If `.env` has the line `SESSION_SECURE_COOKIE=false`, delete it. Without this line, the login cookie is for HTTPS only when `APP_URL` starts with `https://`.
3. Run `docker compose up -d`. The `https` service gets the certificate and renews it. It sends HTTP visitors to HTTPS.
4. Run `./scripts/check.sh` on the server. All lines in the HTTPS part must show `OK`.

The certificates are in the volume `certificates`. They are not in the backup, because the service can get new ones.

On a private network, use your own reverse proxy with the certificate of your organization:

1. Run the proxy on the same host. Let it forward all paths, with WebSockets, to `http://127.0.0.1:8080`. It must replace the `X-Forwarded-For`, `X-Forwarded-Host` and `X-Forwarded-Proto` headers.
2. Set `APP_URL` and `TRUSTED_PROXIES=*`, and keep `APP_BIND=127.0.0.1`. Do not set `COMPOSE_PROFILES`.

Do not use `TRUSTED_PROXIES=*` when people can connect to the application port directly. They could then send a false address to the audit log and the login limit.

### Audit log

- The audit log records logins, failed logins, lockouts, password resets, each change (each form that a logged-in user sends) and each download of a plan, a scenario, an AAR PDF, an evidence package or the POA&M. An event has the time, the user, the route name, the route parameters (record IDs), the HTTP status and the IP address. It never has the form input.
- Administrators see the log at **Audit log** (`/admin/audit`). **Check the chain** checks all events.
- Each event has the SHA-256 hash of the event before it. A PostgreSQL trigger stops updates, deletes and `TRUNCATE`. To check the chain from the command line, run `docker compose exec app php artisan iron-table:audit-verify`. It fails if an event was changed or deleted.
- Limitation: the database role of the application owns the table, so it can turn off the trigger. The hash chain then shows the change. A deletion of the newest events does not break the chain. Keep backups, so that you can compare.

## 9. Live updates

- Browsers use one port only: `APP_PORT` (default 8080).
- `docker/Caddyfile` forwards the path `/app/*` to the `reverb` service. Do not use the URL prefix `/app` for application routes.
- The page gives the browser the public Reverb key at run time. One image works for any host name.

## 10. Known limitations

The design specification lists the open limitations and their plans: `docs/design-specification.html`, section 15.4.
