# Prompt: build the "ERP to HR import" Python tool

Copy everything below the line into a new coding-agent session, in an empty Python project folder.
Updated 2026-11-29 for the HR Management system (Laravel) in `/root/development/hr-management`. The sheet layout
below was generated from that system's code (`App\Support\Employees\EmployeeSheets`), so it is exact.

**Important change:** the HR system imports by **name**, not by code. It matches names to its master records itself and
shows anything it cannot match in red, with recommendations, for a person to fix. So this tool does **not** need to
produce codes. Its job is to export the old ERP's data **cleanly**, and to **pre-clean names to the system's exact master
names** wherever it is sure, so that fewer red boxes appear on the import screen.

---

## Your task

Build a small, reliable **Python command-line tool** that takes employee data from our **old ERP** and produces
**one Excel workbook that our new HR system imports in a single upload** (Employees -> "Import Excel").

Before writing code, **ask me** (one short message, then wait):
1. How can the old ERP's data be read: web pages behind a login, a SQL database, an API, or Excel exports? Which pages/tables hold employees, family, education, experience?
2. Roughly how many employees, and does the ERP show a Bangla name, NID, etc.?
3. Where are the master export files (see "Master name lists") and is there an alias list already?
Do not ask more than that; make sensible choices for the rest and tell me what you chose.

## Hard rules

- **Read-only on the ERP.** Never click, submit, edit or delete anything there. Throttle requests (default 1 request/second, configurable), retry politely with back-off, stop on repeated errors.
- **No secrets in code or git.** Credentials and URLs come from environment variables / a `.env` file that is git-ignored. Provide `.env.example`.
- **Personal data stays local.** Raw scraped data, outputs and logs are git-ignored. Logs must never contain NID, passport, phone numbers or full names: log employee codes only.
- **Never silently guess.** Exact and alias matches are applied automatically; fuzzy matches are only *suggested* in a report. If a name cannot be matched with certainty, **write the ERP's original text unchanged** and report it: the HR system's review screen will offer the person the closest records.
- **Idempotent and resumable.** Scraping caches raw records (SQLite or JSON lines) so a crash does not restart from zero, and mapping/building can be re-run without touching the ERP again.
- Python 3.11+, small dependency list (`requests` or `playwright` only if the ERP needs a browser, `openpyxl`, `rapidfuzz`, `pydantic` or dataclasses, `typer`, `pytest`). Type hints, no global state.

## Pipeline (one command each, plus `all`)

1. `scrape`: read the ERP into the raw cache (one record per employee, plus its family / education / experience lists). Show progress; save after every employee.
2. `map`: load the **master name lists**, clean every name in the raw data (rules below), write `out/unmapped.xlsx` and `out/unmapped.md` (what could not be matched, how many employees each affects, best fuzzy suggestions with scores).
3. `build`: write the import workbook(s) into `out/` (rules below) and `out/report.md`.
4. `all`: scrape (skipped if the cache is fresh), map, build. A `--limit N` flag for trial runs on N employees.

## Master name lists (what the system already knows)

The HR system lets an administrator download each master as an Excel file (the Export button on its page). Put them in `masters/` as downloaded; the tool reads the **name** columns (and the code only as a fallback). Their headings are:

- Departments (page: master-data/departments, sheet 'Departments'): Code | Department Name | Short Name | Description | Active
- Designations (page: master-data/designations, sheet 'Designations'): Code | Title | Category | Serial | Active
- Units (page: master-data/units, sheet 'Units'): Unit Code | Short Form | Unit Name | Location | Contact Person | Phone Number | Email | Active
- Grades & Pay Scales (page: master-data/grades, sheet 'Grades'): Grade | Type | Formula | Active
- Sections (page: master-data/sections, sheet 'Sections'): Code | Section Name | Department Code | Active
- Cost Centers (page: master-data/cost-centers, sheet 'Cost Centers'): Code | Cost Center Name | Active
- Employee Categories (page: master-data/employee-categories, sheet 'Employee Categories'): Code | Employee Category Name | Active
- Employment Types (page: master-data/employment-types, sheet 'Employment Types'): Code | Employment Type Name | Active

Cleaning rules, in this order, per field (Department, Designation, Section, Unit, Cost Center, Grade, Employee Category, Employment Type):
1. **Alias file** `aliases.csv` (`field,erp_value,master_name`): a human decision, always wins.
2. **Exact match** after normalising both sides (casefold, trim, collapse spaces, drop punctuation, "&"="and", "Sr."="Senior", "Mgr"="Manager"; one easily extended abbreviation dictionary) -> write the master's **exact name** (the Name column, e.g. `Human Resources`, `Senior Executive`).
3. Otherwise **unmapped**: write the ERP text unchanged, record it in the unmapped report with fuzzy suggestions (rapidfuzz, top 3, score 0-100). Never apply a fuzzy match by yourself.

Special cases:
- **Sections** are unique only *within a department*: match the section name inside the employee's own department.
- **Designations** have a category (Merchandising, General ...). The same title can exist in two categories: if two designations share the name, report it as ambiguous and write the ERP text unchanged.
- **Grade** is the grade number (e.g. `301`), written as text.
- **Reporting To** is the manager's **Employee Code** (preferred) or full name. Prefer the code when the ERP has it.
- A blank in the ERP is a blank cell. Never write "N/A", "-", "null".

## Output workbook (this is the contract; headings must match exactly)

One `.xlsx`, sheets named exactly `Employees`, `Family`, `Education`, `Experience` (a sheet with no rows may be omitted). Row 1 = headings below, then data from row 2. **No sample rows needed.** Every column is written as **text** (set the cell type to string) so Excel never turns `01712345678` into a number or `05-06-2020` into a date; dates are written as text `dd-mm-yyyy`.

**Required** columns must be filled for an employee to be added; everything else is optional, so write only what the ERP really has. **Employee Code** is the ERP's own employee code, unchanged: it is the key, and uploading again updates the same employees.

### Sheet `Employees`
One row per employee: who they are, where they work and their ID numbers and addresses.

| Column heading | Required | Type | Accepts |
|---|---|---|---|
| Employee Code | **yes** | code | letters, digits, - _ . / ; no spaces; max 50 |
| Full Name | **yes** | text | text |
| Name (Bangla) | no | text | text |
| Father's Name | no | text | text |
| Mother's Name | no | text | text |
| Date of Birth | no | date | text dd-mm-yyyy |
| Gender | no | enum | male, female, other |
| Blood Group | no | enum | A+, A-, B+, B-, AB+, AB-, O+, O- |
| Marital Status | no | enum | single, married, divorced, widowed |
| Religion | no | text | text |
| Nationality | no | text | text |
| Department | **yes** | lookup | the NAME of the department as in the system (see master export: name / short_name) |
| Designation | **yes** | lookup | the NAME of the designation as in the system (see master export: title) |
| Section | no | lookup | the NAME of the section as in the system (see master export: name) |
| Unit | no | lookup | the NAME of the unit as in the system (see master export: name / short_form) |
| Cost Center | no | lookup | the NAME of the cost center as in the system (see master export: name) |
| Grade | no | lookup | the NAME of the grade as in the system (see master export: name) |
| Employee Category | no | lookup | the NAME of the employee category as in the system (see master export: name) |
| Employment Type | no | lookup | the NAME of the employment type as in the system (see master export: name) |
| Reporting To | no | employee | manager: Employee Code or full name |
| Employment Nature | no | enum | probation, permanent, contract |
| Joining Date | **yes** | date | text dd-mm-yyyy |
| Confirmation Date | no | date | text dd-mm-yyyy |
| Status | no | enum | active, inactive, resigned, terminated, retired |
| NID Number | no | text | text (keep as text, never a number) |
| Birth Certificate No | no | text | text (keep as text, never a number) |
| Passport Number | no | text | text (keep as text, never a number) |
| TIN Number | no | text | text (keep as text, never a number) |
| Driving License No | no | text | text (keep as text, never a number) |
| Present Village/Road | no | text | text |
| Present Post Office | no | text | text |
| Present Police Station | no | text | text |
| Present District | no | text | text |
| Present Country | no | text | text |
| Permanent Village/Road | no | text | text |
| Permanent Post Office | no | text | text |
| Permanent Police Station | no | text | text |
| Permanent District | no | text | text |
| Permanent Country | no | text | text |

### Sheet `Family`
One row per family member. An employee may have several rows. Skip the sheet if the old system has none.

| Column heading | Required | Type | Accepts |
|---|---|---|---|
| Employee Code | **yes** | employee | the ERP employee code |
| Relation | **yes** | enum | father, mother, spouse, child, other |
| Name | **yes** | text | text |
| Occupation | no | text | text |
| Mobile Number | no | text | text (keep as text, never a number) |
| NID Number | no | text | text (keep as text, never a number) |
| Date of Birth | no | date | text dd-mm-yyyy |
| Nominee | no | yesno | Yes / No |
| Nominee Share % | no | decimal | number 0-100 |

### Sheet `Education`
One row per degree or certificate. An employee may have several rows.

| Column heading | Required | Type | Accepts |
|---|---|---|---|
| Employee Code | **yes** | employee | the ERP employee code |
| Degree | **yes** | text | text |
| Institution | no | text | text |
| Board/University | no | text | text |
| Passing Year | no | int | a year, 1900-2100 |
| Result | no | text | text |
| Result Out Of | no | decimal | number 0-100 |

### Sheet `Experience`
One row per previous employer. An employee may have several rows. Service at this company comes from the Joining Date, so do not repeat it here.

| Column heading | Required | Type | Accepts |
|---|---|---|---|
| Employee Code | **yes** | employee | the ERP employee code |
| Organization | **yes** | text | text |
| Designation | no | text | text |
| From | no | date | text dd-mm-yyyy |
| To | no | date | text dd-mm-yyyy |
| Leaving Reason | no | text | text |

Normalise before writing: gender -> male/female/other; blood group -> `A+`, `O-` ...; marital status, nature, status -> the listed values; Yes/No for Nominee; passing year as 4 digits; dates as `dd-mm-yyyy` text (parse day-first; reject impossible dates and report them instead of writing them); trim names; keep Bangla text as is (UTF-8).
Child rows (Family, Education, Experience) must carry the **same Employee Code** as their Employees row. If an employee has family rows in the file, they **replace** that employee's saved family in the system, so write *all* of an employee's rows for a sheet, or none.

**Size limits per file:** at most 3,000 employees and 15,000 rows per child sheet, 10 MB. Split bigger exports into `employee-import-001.xlsx`, `-002.xlsx` ... **by employee** (an employee and all their child rows stay in the same file; a manager in another file is linked once that file has been uploaded, so upload managers' files first).

## What the HR system does with the file (so you know what "good" looks like)

The person uploads the workbook and sees a review before anything is saved. Names that match a master record (ignoring case, spacing, punctuation, common abbreviations) are linked automatically. Every name that matches nothing is shown **once**, in a red editable box, with the closest records recommended; the person picks or retypes it, and can ask the system to remember the choice. An employee with an unmatched name is left out until it is fixed. So the closer this tool gets names to the master names, the fewer red boxes remain.

## Report (`out/report.md`)

Employees read, written, left out; per required column how many are missing (with the employee codes, up to 50); per cleaned field how many matched by alias / exact / unmapped; every unmapped value with its count and suggestions; rows dropped for bad dates; duplicates of Employee Code (stop and report, never merge). End with the next steps: add missing records in Master Data or add aliases, re-run `map` + `build`, then upload each workbook (Employees -> Import Excel) and fix whatever is still red before confirming.

## Tests (pytest, no real ERP data)

- Normalisers (names, dates `25-01-2025`, `25/01/2025`, `2025-01-25`, Excel serials, blood group, gender, phone with leading zero preserved).
- Cleaning: alias beats exact, exact beats fuzzy, fuzzy never auto-applies, section scoped to department, ambiguous designation reported and left unchanged.
- Builder: a small fake raw dataset produces a workbook whose sheet names and headings equal the contract above, all cells are strings, child rows share the employee code, files split by employee.
- A schema check test that reads the heading list from one place (`schema.py`) used by both the builder and the test.

## Done means

`tool all --limit 20` on a trial run produces a workbook that the HR system's Import screen accepts with no "column missing" error, `report.md` is readable by a non-programmer, no personal data is in the logs, and `README.md` explains setup, each command and how to add aliases in under one page.
