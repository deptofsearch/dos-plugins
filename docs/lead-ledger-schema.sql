-- DoS lead ledger schema (plugin-architecture.md item 11, decision 7).
-- Postgres on Neon. Applied 2026-12-21 to the ledger's production branch.
-- Every write goes through the n8n sub-workflow "Ledger - Write"; nothing else writes here.
-- Erasing a person (person.erased) is one DELETE from people; their events go with it.
begin;
create table people (
id bigint generated always as identity primary key,
email text not null check (email = lower(btrim(email)) and position('@' in email) > 1),
name text,
phone text,
sites text[] not null default '{}',
first_seen_at timestamptz not null default now(),
last_seen_at timestamptz not null default now(),
unsubscribed_email_at timestamptz,
unsubscribed_phone_at timestamptz,
unsubscribed_text_at timestamptz,
constraint people_email_key unique (email)
);
create table lead_events (
id bigint generated always as identity primary key,
event_id uuid not null,
envelope_schema text not null default 'dos.lead/1',
type text not null,
site_key text not null,
occurred_at timestamptz not null,
received_at timestamptz not null default now(),
person_id bigint not null references people (id) on delete cascade,
share_with_agent boolean not null default false,
envelope jsonb not null,
route_status text not null default 'pending' check (route_status in ('pending', 'routed', 'ledger_only', 'flow_archived', 'failed')),
routed_at timestamptz,
route_note text,
constraint lead_events_event_id_key unique (event_id)
);
create index lead_events_site_time on lead_events (site_key, occurred_at desc);
create index lead_events_person on lead_events (person_id);
create index lead_events_to_route on lead_events (received_at) where route_status = 'pending';
comment on table people is 'DoS lead ledger: one row per person, keyed by lowercased email. Written only by the n8n sub-workflow Ledger - Write.';
comment on table lead_events is 'DoS lead ledger: every dos.lead/1 envelope, raw. Written only by Ledger - Write. event_id is unique, so a retried lead is stored once.';
commit;
