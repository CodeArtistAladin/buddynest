# BuddyNest

BuddyNest is a private event hub for friends and colleagues. Members can create accounts, browse events, register by submitting event forms, and discuss events. Administrators can manage events, review submissions, handle access requests, and view activity.

## What this repository contains

- `index.html` and `assets/`: the ready-to-serve website interface.
- `api.php`: the PHP API used by the interface.
- `database.sql`: the MySQL tables required by the API.
- `config.local.php.example`: a safe local configuration template.
- `previous version/`: retained historical source and sample files; it is not required to run the current root-level site.

## Run locally with XAMPP and VS Code

### 1. Put the project under XAMPP

Install XAMPP, then place or clone this project in XAMPP's `htdocs` directory. For example:

```text
C:\xampp\htdocs\buddynest2.0
```

Open that folder in VS Code using **File → Open Folder**. Do not open `index.html` directly from Windows; Apache must serve it so PHP API requests work.

### 2. Start Apache and MySQL

Open the XAMPP Control Panel and start **Apache** and **MySQL**.

### 3. Create and initialize the database

1. Open `http://localhost/phpmyadmin/`.
2. Create a database named `buddynest` using the `utf8mb4` character set/collation.
3. Select that database, choose **Import**, select this project's `database.sql`, and run the import.

### 4. Add private database settings

From the project directory, copy the example config:

```powershell
Copy-Item config.local.php.example config.local.php
```

Open `config.local.php` in VS Code and set its `host`, `name`, `user`, and `password` values for your local MySQL setup. The example uses the common XAMPP defaults: host `127.0.0.1`, database `buddynest`, user `root`, and an empty password. If you have set a MySQL password, enter it instead.

`config.local.php` is intentionally excluded from Git. Do not commit it or put real credentials in `api.php`, `README.md`, or any sample file.

### 5. Open BuddyNest

Visit:

```text
http://localhost/buddynest2.0/
```

On a new database, use the setup screen to create the first Main Admin account. After that, sign in with that account to manage the community.

The contact link currently uses a non-personal placeholder address. Replace it with an address intended for public display before using the site publicly.

## Deploying to InfinityFree

1. Import `database.sql` into the hosting database using phpMyAdmin.
2. Create `config.local.php` privately with the database connection details provided by the host. Do not commit this file.
3. Upload `index.html`, `api.php`, `.htaccess`, `config.local.php`, and the contents of `assets/` to the site's `htdocs` directory. Keep the `assets` directory structure intact.
4. Open the site and create the first Main Admin account.

Do not upload `database.sql` as a public website file. The `.htaccess` file blocks direct web access to the SQL file and private config if either is accidentally placed in the document root.

## GitHub and credentials

Commit `database.sql` and `config.local.php.example`; never commit `config.local.php` or hosting-details files. If a database password has already been published, change it at the host and update the private config.
