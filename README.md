# Bulk Category Creator for Moodle

Bulk-create nested course categories and courses from a form, CSV file, or visual tree builder.

## Features

- **Create by Form** — define any number of hierarchy levels with comma-separated values
- **Create from CSV** — import category structures OR full courses with teacher enrolment
- **Build Structure** — visually plan a category tree before creating
- **Bulk Manager** — rename, delete, hide/show multiple categories at once
- **Templates** — save and reuse configurations every semester
- Existing categories are never duplicated (find-or-create)
- Full audit log of every operation

## Requirements

| Item | Minimum |
|------|---------|
| Moodle | 4.2 |
| PHP | 8.0 |

## Installation

1. Download the ZIP from the Moodle Plugins Directory
2. Go to **Site administration → Plugins → Install plugins**
3. Upload the ZIP and click **Install plugin from the ZIP file**
4. Follow the on-screen upgrade steps

**Manual install:**
1. Extract the ZIP
2. Copy the `bulkcategory` folder to `[moodleroot]/local/`
3. Go to **Site administration → Notifications** to complete install

## Usage

### Create Category Structure

1. Go to **Site administration → Courses → Bulk Category Creator**
2. In **Step 1**, click **📌 Create under this** on the target category
3. Choose a tab: **Create by Form**, **Create from CSV**, or **Build Structure**
4. Click **Preview Categories** → review → **Confirm**

### CSV Format — Category Structure

First row = column headers. Each row = one exact path. Parent is selected in Step 1.

```
Session,Shift,Semester,Section
Fall-2026,Morning,Semester 1,Section A
Fall-2026,Morning,Semester 1,Section B
Fall-2026,Afternoon,Semester 2,Section A
```

### CSV Format — Courses + Teacher Enrolment

Switch the toggle in the CSV tab to **Courses + enrol teachers**.
Last 3 columns are always: Course Full Name, Course Short Name, Teacher Email.

```
Faculty,Department,Program,Session,Shift,Semester,Section,Course Full Name,Course Short Name,Teacher Email
Faculty of Computing,CS,BSCS,Fall-2026,Morning,Semester 1,Section A,Intro to Programming,CS101-F26,teacher@uni.edu
```

- Course Short Name must be globally unique in Moodle
- Leave Teacher Email blank to skip enrolment
- Categories are created automatically if they do not exist

### Manage Categories

Click **Manage / Edit / Delete** to rename, delete, or hide/show categories in bulk.

## Settings

**Site administration → Plugins → Local plugins → Bulk Category Creator**

| Setting | Description |
|---------|-------------|
| Allow Category Managers | Grants access to Category Managers, not just admins |

## License

GNU GPL v3 or later — http://www.gnu.org/copyleft/gpl.html

## Author

SA Shirani — https://github.com/Shiranis
