# City Admin: CRUD, Search, Carbon Credits and System Log

Research notes for the City Admin app added to the prototype. The app is at
`app/pages/admin/dashboard.html` and its API is `app/api/admin/index.php`.

## 1. Who the admin is

The requirements name **City Admins** separately from station staff, supervisors, council
viewers, facility staff, auditors and platform admins (FR76). A City Admin owns the city's
settings and money decisions, but does not replace station staff at the scale.

The prototype uses a single demo PIN (`9999`, stored in the `admin_pin` setting). Real use
needs the role-based accounts from the ERD, not a shared PIN.

## 2. What the admin should be able to CRUD and search

"CRUD" here follows the product rule that **records are never deleted** (Rules, FR31). The
"delete" step is therefore a status change such as inactive, retired, lost or void, and the
change is logged.

| Entity | Create | Read / search | Update | Deactivate or status | Never | Source |
|---|---|---|---|---|---|---|
| Suppliers | Register a supplier as pending | Search by ID, name, mobile or section; filter by status | Name, type, section, mobile, payout channel and account, tag, language, ubak flag | Active ↔ inactive; pending/rejected activation stays with station staff | Delete; collect government IDs | FR1, FR2, FR10–FR12, FR76, FR78 |
| Crates | Add a crate with tare and capacity | Search by crate code, supplier or status | Tare, capacity, assigned supplier | Reassign, retire, mark lost, reactivate; keep `crate_events` history | Delete history | FR5–FR7, FR78 |
| Staff accounts | Add a station staff account | Search by name or station | Name, station, PIN, active flag | Deactivate, but not the last active staff member at a station | Delete; show PINs in lists | FR76, FR78 |
| Stations | Add a weigh station | Search by name | Name | Deactivate only when no active staff remain | Delete history | FR77, FR78 |
| Rates | Add a new dated rate version | Search history by changed-by or rate | Never edit an old version | A new version supersedes by effective date | Edit or delete past rates | FR28, FR36, FR41 |
| Settings | — | Search key, value or note | Payout threshold, baseline mode, funding flag, flag multiple, carbon factor, admin PIN, labels | Values are settings, not code | Hard-code city values | NFR13 |
| Payouts | Generate the payout list | Search by reference, supplier or status | — | Approve list; mark sent, failed or returned | Delete; hold money | FR43–FR47, FR50 |
| Applications | Supplier self-application (public or staff) | Search pending applications | — | Activate or reject in the station app | Let a pending supplier earn | FR10–FR12 |
| Carbon credits | Generate a batch from verified diversion | Search credit number, status, registry or notes | — | Verify, issue, retire, void | Delete; count a drop-off twice | FR83 |
| System log | Written by the system only | Search actor, action, entity, detail and date; filter by action/entity | — | — | Edit or delete a row | FR79 |

### Search behaviour that matters

- One search box per entity, with the fields people actually know: supplier name/ID/mobile,
  crate code, staff name, station name, payout reference, credit number.
- Filters where a list can grow: supplier status, log action, log entity and date range.
- Results are paged (25 rows) and show the total, so the admin knows whether a search is
  complete.
- Search is server-side, so it still works when the list is larger than one screen.

## 3. Carbon Credits

### What a credit batch is

One carbon credit batch represents a period of **verified diversion** converted to tonnes of
CO2e. It is not a payment and does not change a supplier's balance.

### Eligibility (prototype rule)

A drop-off is counted only when all of these are true:

1. It is not rejected.
2. The facility confirmed it (`composted = 1`).
3. The supplier is tagged **additional** (waste that would otherwise have gone to the
   landfill). Existing diversion is not counted again.
4. It falls inside the selected period.
5. It has not already been used in another batch.

The database enforces rule 5 with a unique `dropoff_id` in `carbon_credit_dropoffs`.

### Calculation

```
basis_kg     = sum of the latest corrected net kg for the eligible drop-offs
tonnes_co2e  = basis_kg × factor_kg_co2e_per_kg ÷ 1,000
```

The factor is a setting (`carbon_factor_kg_co2e_per_kg`). The seed value `0.5800` is a
**sample**, not a verified local factor, and must be replaced before real use. The factor used
is copied onto each batch so later setting changes do not rewrite history.

### Lifecycle

```
draft ──verify──> verified ──issue──> issued ──retire──> retired
  │                    │
  └──────void──────────┴──────> void
```

- **Verify**: an admin checks the linked drop-offs.
- **Issue**: the batch gets a registry reference.
- **Retire**: the credits are used or cancelled; a note is required.
- **Void**: a draft or verified batch is cancelled with a reason.

Every action is written to `carbon_credit_events` and to the system log.

### Export

`carbon_csv` downloads the batch header and every linked drop-off (record number, date,
supplier, net kg, corrected kg, grade, facility confirmation and station). This is the
"verified diversion records in a form that can support carbon credits" required by FR83.

### Tables

| Table | Purpose |
|---|---|
| `carbon_credits` | One row per batch: period, basis, factor, tonnes, status, registry reference, actors and timestamps |
| `carbon_credit_dropoffs` | Links each drop-off to one batch; unique on `dropoff_id` |
| `carbon_credit_events` | Append-style history of generate, verify, issue, retire and void |

## 4. System Log

`audit_log` is the system log. It is append-only: two database triggers refuse any `UPDATE`
or `DELETE`.

| Column | Use |
|---|---|
| `actor` | Who did it (`admin City Admin`, `staff 1`, `supplier S-0112`, `public`, `Seed data`) |
| `action` | Short verb: `sign_in`, `supplier_update`, `payout_approve`, `carbon_issue`, `dropoff`, `correction`, etc. |
| `entity_type`, `entity_id` | What changed, so the row can be traced to a record |
| `detail` | Human-readable summary |
| `before_data`, `after_data` | JSON snapshots for edits |
| `ip` | Request address |
| `created_at` | Philippine time |

The admin app can search and filter the log but cannot change it. The log records sign-ins,
supplier/crate/staff/station changes, rate versions, settings, payout list and approvals,
carbon credit actions, drop-offs, corrections, applications and manifests.

## 5. Deliberate limits of this prototype

The prototype schema is smaller than the team's ERD. These admin areas are researched above
but not built yet:

- Facilities and facility intake/matching.
- Market sections as their own CRUD screen (the supplier record still holds a free-text section).
- Devices/station phones.
- Users, roles and per-city tenancy (FR76, FR77).
- Cost settings, funding sources and payout thresholds as versioned screens.
- Billing, reports, executive PDF and public transparency page.
- Supervisor approval threshold for corrections (still `[TBD]`).
- Real authentication and password reset (the admin uses a demo PIN).

These are listed so the CRUD research is complete even though the prototype stops at the
smaller schema.
