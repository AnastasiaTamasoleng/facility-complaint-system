# CampusOps — Facility Complaint and Service Request System

Web-based campus facility complaint and maintenance management system (**CampusOps** — Case 4), built with **PHP 8+** and **MySQL** following the **TO-BE Process** workflow for Reporters, Facilities Staff, and Field Technicians.

## Core Features & Role Workflows
- **Authentication & Profile Management:** User registration, login, password reset, avatar upload (`JPG`, `PNG`, `WEBP`), and role-based access control (`student`, `lecturer`, `staff`, `facilities_staff`, `field_technician`, `admin`).
- **Reporter Workspace:**
  - Submit structured complaints (`title`, `location`, `category`, `description`) with **1–3 required photos** and **0–1 optional video**.
  - Automatic unique Ticket ID generation (`TCK-YYYYMMDD-XXXX`) with initial `Open` status.
  - Real-time status & resolution note tracking in **My Requests**, plus **soft-delete** support while the ticket is still in review (`Open` / `In Review`).
- **Facilities Console (`Facilities Staff`):**
  - Search and filter tickets by building/location and status.
  - Conditional **Valid Report?** gate (`Valid` vs `Invalid`), priority assignment (`Low`, `Medium`, `High`, `Critical`), technician (PIC) assignment, and resolution/rejection notes.
- **Field Technician Workspace (`Field Technician`):**
  - Dedicated task list showing validated tickets assigned to the technician, complete with uploaded photo/video evidence, progress notes, and `Resolved` status updates.

## Repository Structure
- `config/db.php` — Database connection settings (`PDO`) and application flags (`ALLOW_ROLE_SWITCH_DEV`)
- `database/schema.sql` — MySQL database schema (`users`, `tickets`, `ticket_attachments`)
- `includes/auth.php` — Session management, authentication guards, and role helpers
- `includes/layout.php` — Shared UI layout, navigation sidebar, and status/priority badges
- `public/` — Web root containing `index.php`, `ticket_create.php`, `ticket_detail.php`, `profile.php`, auth pages, `assets/`, and `uploads/`
- `.github/workflows/ci.yml` — GitHub Actions CI workflow for PHP syntax linting and server smoke checks

## Running the Application Locally
1. **Prerequisites:** PHP 8.1+ (with `pdo_mysql` extension enabled) and MySQL / MariaDB (e.g., via XAMPP or Laragon).
2. **Import Database:**
   - Open phpMyAdmin or MySQL CLI and import `database/schema.sql` to create `campusops_db`.
3. **Configure Database Connection:**
   - Verify database credentials (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`) in `config/db.php` (copy `.env.example` to `.env` as reference if needed).
4. **Start the Local PHP Server:**
   ```bash
   php -S localhost:8000 -t public