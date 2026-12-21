# Lead ledger in n8n: build plan

Status: built and tested, 2026-12-21. Covers phase 9's first two pieces from
`plugin-architecture.md` item 11: the `Ledger - Write` sub-workflow and the nightly backup.
The backup and the error alert are published; `Ledger - Write` stays unpublished until the
intake is. The intake webhook (`DoS - Lead Intake`) and Follow Up Boss routing
come after, in their own plan.

What exists already:

- Neon tables `people` and `lead_events` (`docs/lead-ledger-schema.sql`), empty and tested.
- An n8n Postgres credential for the ledger, tested. Its password lives only in n8n.

## Where things go in n8n

- A new folder, **DoS Leads**, holds every workflow in this plan and the intake later.
- Names start with `DoS Leads - `, except `Ledger - Write`, the name the architecture plan uses.
- No Code nodes. The instance has had Code-node runner timeouts, so all parsing happens in SQL.

## 1. `Ledger - Write` (sub-workflow)

The only thing that writes to the ledger. The intake calls it after it checks a lead's signature,
and replies 200 to the site only when this returns `ok`.

**Input:** one field, `envelope`: the `dos.lead/1` lead exactly as the site sent it.

**Steps:**

1. **Check the envelope.** One Postgres query reads the JSON and confirms the fields the
   tables need: `event_id` (a UUID), `type`, `site.key`, `person.email` and `occurred_at`.
   A bad envelope returns `ok: false` with the reason; nothing is written.
2. **Store it.** One more query, a single transaction, with the envelope passed as a query
   parameter (never pasted into the SQL text):
   - Add the person, or update them if the email is already known: last seen, the site added
     to their list, name and phone filled in only if empty.
   - A `person.unsubscribed` lead sets the matching unsubscribe dates (see below).
   - Add the lead to `lead_events`. If its `event_id` is already stored, add nothing.
3. **Return** `ok`, `reason` (why a lead was rejected, otherwise empty), `duplicate`, `erased`
   and the row IDs. The column is named `reason`, not `error`: n8n treats an output field called
   `error` as a failed step, which made every rejected lead retry twice and take 10 seconds.

**Unsubscribe channels.** A `person.unsubscribed` lead may list the channels it covers in
`context.channels`, an array of any of `"email"`, `"phone"` and `"text"`. Each listed channel
gets its own unsubscribe date (`unsubscribed_email_at`, `unsubscribed_phone_at`,
`unsubscribed_text_at`). If `context.channels` is missing or is not an array, the lead counts as
an unsubscribe from all three. A date, once set, is never cleared by a later lead; re-subscribing
needs its own lead type, decided with the legal review (open decision 9). Sites should always
send `context.channels`, so an unsubscribe from email alone doesn't also stop calls and texts.

**Erasing a person.** A `person.erased` lead deletes the person; their leads go with them.
It still stores nothing about the request beyond n8n's own execution log, which the existing
execution sweep clears after 48 hours.

**Failures:** if Neon can't be reached (for example while it wakes from sleep), the node retries
3 times, 5 seconds apart. After that `Ledger - Write` fails, the intake replies with an error,
and the site keeps the lead in its outbox and sends it again on its next 5-minute run.
Nothing is lost.

**Tests** (run in n8n with test leads, before anything is published):

| Test | Expected |
|---|---|
| New lead | 1 person, 1 lead |
| Same lead sent again | still 1 lead, `duplicate: true` |
| Same person from a second site | still 1 person, both sites listed |
| Email in capitals | stored lowercase, matched to the same person |
| Missing `event_id` or email | `ok: false`, nothing written |
| `person.unsubscribed` lead with `channels: ["email"]` | email date set, phone and text not |
| `person.erased` lead | person and their leads gone |

Test leads use the site keys `test` and `test-2` and `@example.com` emails. A test workflow,
`DoS Leads - Ledger Write Tests`, runs all of these in order, checks the ledger and then deletes
the test rows. All passed on 2026-12-21 and the ledger is empty.

## 2. `DoS Leads - Nightly Ledger Backup`

Neon's free plan can restore only the last few hours, so this keeps the real backup.

**Every night at 2:40 AM Pacific** (clear of the 3:13 execution sweep):

1. Read both tables from Neon.
2. Write one compressed file, `dos-lead-ledger-YYYY-MM-DD-HHmm.json.gz` (Pacific time), with the
   export time and every row of both tables, read in one query so the two match.
3. Upload it to a private Google Drive folder, **DoS Lead Ledger Backups**, using the existing
   Google Drive credential. The folder is not shared with anyone.
4. Compare the row counts with the last run, kept in the n8n data table `dos_leads_backup_log`,
   and record tonight's counts there.
5. **Email the owner** if either table has fewer rows than the last run (an unexpected drop,
   apart from erasures). A failed export or upload reaches the owner through the error alert.
6. Move backups older than 30 days to Drive's trash, which Drive empties after another 30 days.

A **Run backup now** button runs the same steps by hand.

**Privacy:** backups hold personal data. Because they age out after 30 days (plus up to 30 in
Drive's trash, unless the trash is emptied sooner), a person erased from the ledger is gone from
every backup within 60 days. That window belongs in the privacy policy
(open decision 9, legal review).

**Restore test** (before phase 10 sends real leads): a one-off workflow loads the latest backup
into a new Neon child branch and checks the row counts match. The test branch is deleted
afterwards.

## 3. `DoS Leads - Error Alert`

The error workflow for everything in the folder. It emails the owner with the workflow name, the
failed step, the error and a link to the run, at most once an hour per workflow. When it last
emailed for each workflow is kept in the n8n data table `dos_leads_alert_log`, so the alert
still works when Neon is down. n8n only accepts a published workflow as an error workflow, so the
alert has to be published before the others can point at it.

## Order and approvals

1. Create the folder and the three workflows, unpublished.
2. Run the `Ledger - Write` tests, then delete the test rows.
3. Run the backup once by hand and check the file in Drive.
4. **The owner approves publishing.** Publish the backup (its schedule starts) and the error alert.
   `Ledger - Write` is published when the intake is.
5. Restore test, before phase 10.

## Choices made

- Backup location: Google Drive, already connected to n8n.
- Backup retention: 30 days.
- Alerts go to the owner's usual email.
