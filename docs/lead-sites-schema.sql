-- DoS lead ledger: site keys for the lead intake (docs/lead-intake-n8n-plan.md).
-- Run once in Neon's SQL editor, after lead-ledger-schema.sql.
-- This file holds no keys. Keys are made in Neon (see the end) and copied by hand
-- into each site's wp-config.php as DOS_LEADS_KEY.

begin;

-- HMAC and random bytes for checking and making keys.
create extension if not exists pgcrypto;

create table lead_sites (
  id          bigint generated always as identity primary key,
  site_key    text not null check (site_key ~ '^[a-z0-9][a-z0-9-]{0,62}$'),
  secret      text not null check (length(secret) >= 32),
  active      boolean not null default true,
  created_at  timestamptz not null default now(),
  retired_at  timestamptz,
  constraint lead_sites_retired_when_inactive check (active = (retired_at is null))
);

create index lead_sites_active_key on lead_sites (site_key) where active;

comment on table lead_sites is
  'One row per signing key for a site''s DoS Leads plugin. A site may have two active keys while '
  'one is being rotated. Read only by the lead intake''s signature check. Never exported by the '
  'nightly backup; a lost key is replaced, not restored.';

commit;

-- Making a key (run on its own; copy the secret it returns into the site's wp-config.php):
--   insert into lead_sites (site_key, secret)
--   values ('<site key>', encode(gen_random_bytes(32), 'hex'))
--   returning id, site_key, secret;
--
-- Retiring a key once the site uses its new one:
--   update lead_sites set active = false, retired_at = now() where id = <id>;
