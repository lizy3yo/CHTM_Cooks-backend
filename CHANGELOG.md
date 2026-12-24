# Changelog

All notable changes to the CHTM Cooks backend API are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.14] - 2026-12-25

### Added
- A deed of donation can carry a photo for each piece of equipment. It is
  saved on new equipment and on equipment without a photo, and never
  replaces one.

## [2.0.13] - 2026-12-25

### Added
- Request, walk-in and return lines carry the equipment's size
  (`specification`), so same-name equipment can be told apart.

### Changed
- A refused form answers with the first real reason instead of
  "Validation failed".
- Notifications and emails say "declined" and "approved" without naming
  the instructor, because an admin can decide too.

### Fixed
- Request pickup and return times are read as Philippine time. They were
  saved 8 hours late.
- "Fix the count" works for any equipment, and no longer counts donated
  pieces twice.
- Importing equipment keeps donated pieces and last month's count.
- A donation dated today is accepted before 8 AM.
- Recently deleted shows whole days left.
- "Message a person" in support chat is no longer answered by ARIA, and
  ARIA's reply comes back with the message it answers.
- Replacement cases show the custodian's own words, not computer text.

## [2.0.10] - 2026-12-24

### Added
- Email can be sent over HTTPS through the Gmail API or Brevo, for hosts
  that block SMTP. Nothing changes until `MAIL_MAILER` is changed.

### Changed
- Students can book only the day after tomorrow or the day after that
  (`maxAdvanceDays` defaults to 3, was 7).
- The four base staff accounts sign in without a two-factor code.

### Security
- The four base staff accounts are never emailed and get no password
  reset link, because those addresses are not the lab's inboxes.

## [2.0.8] - 2026-12-20

### Added
- The borrowing register report takes `focus`, `day_from`, `day_to`,
  `dow` and `hour`, so a report card or chart can list the records behind
  its number.
- The out and overdue report returns `openCases`, the requests with
  replacement pieces still owed.

### Fixed
- The requests-per-day and busiest-hours charts count in Philippine time
  instead of UTC.

## [2.0.6] - 2026-12-19

### Added
- Admins join the superadmin on the support desk: they see every ticket
  and reply, change status and mark read; replies carry their own name.
- Admins may cancel any request before pickup.

## [2.0.5] - 2026-12-19

### Added
- Admins may record walk-ins and process walk-in returns for any class.
- `walk_in_transactions.returned_by` saves who processed each return;
  walk-in responses include `recordedByRole`, `returnedBy` and
  `returnedByRole`. Needs `php artisan migrate`.

### Changed
- Accounts that processed walk-in returns can't be deleted, so the
  record of who did it is kept.

## [2.0.4] - 2026-12-19

### Changed
- Admins may approve and decline any class's borrow request, like the
  superadmin. Cancel and mark missing stay superadmin-only.

## [2.0.3] - 2026-12-19

### Added
- Replacement cases for walk-ins returned damaged or missing; walk-ins
  become `resolved` once every piece is received. Needs `php artisan
  migrate`.

### Fixed
- Deleting no longer erases history: equipment out on loan, booked or owed
  can't be deleted, equipment with history stays hidden on permanent
  delete, and users and classes with records are refused.
- Unreadable dates, `limit=0` and unknown category ids no longer return 500.
- Renaming a category updates its equipment; restoring equipment brings its
  deleted category back.
- No self-deactivate or self-delete; imported accounts must change their
  password; no duplicate or overfull classes, and only students enroll;
  overdue reminders only when overdue; walk-in return date not before the
  borrow date; support replies return their messages.

### Security
- Instructors see only their own classes in request notifications, the
  inventory variance report, stock history and analytics filter labels.
- Replayed (copied) API calls are refused; the analytics 500 no longer
  includes the internal error message.

## [2.0.2] - 2026-12-18

### Added
- Donation report rows include `picture`, the equipment's photo.

### Security
- Role scoping tightened (instructors see only their classes' students,
  custodians see no admins, students see no classmates); donations and
  reconcile are staff only.
- Rate limits and lockouts keyed on the real client IP; refresh tokens
  rotate; password reset and change sign out other sessions; reset tokens
  stored hashed.
- Uploads and image URLs limited to our Cloudinary folders; CSV exports
  escape formulas; JWT secrets must be 32+ bytes. Needs `php artisan
  migrate` and `BFF_SHARED_SECRET` on both servers.

## [2.0.1] - 2026-12-17

### Added
- `POST /api/cart/batch` and the `ifAbsent` option on `POST /api/cart`, so
  required items are added once without raising quantities (from 1.x).

### Fixed
- Catalog pages read the equipment out for every item in one grouped query
  instead of one query per item, and the count still includes walk-ins.

## [2.0.0] - 2026-12-17

### Added
- Replacement cases: `ratio` (1:3 by default) and `unit_price` columns, and a
  `replacement_obligation_events` history table (migration
  `2026_12_17_100000`).
- `PATCH /api/replacement-obligations/{id}/ratio`,
  `PATCH /api/replacement-obligations/{id}/price` and
  `POST /api/replacement-obligations/{id}/ping`.
- Role dashboards: `GET /api/dashboard/superadmin`, `/instructor`, `/student`.
- Profile photos and record ids in report, register and walk-in rows.
- Report tables, the equipment change ledger, the security audit and two-step
  verification.

### Changed
- One open request per student, blocked while a replacement case is pending.
- Booking window: from the day after tomorrow up to `maxAdvanceDays` (now 7),
  counted in Asia/Manila.
- Admins can create and adjust equipment; instructors can edit an item's name,
  category, specification and description only.

### Upgrade notes
- Run `php artisan migrate` before deploying.

## [1.0.0] - 2026-10-15

The first production release.

[2.0.1]: https://github.com/lizy3yo/CHTM_Cooks-backend/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/lizy3yo/CHTM_Cooks-backend/compare/v1.0.0...v2.0.0
[1.0.0]: https://github.com/lizy3yo/CHTM_Cooks-backend/releases/tag/v1.0.0
