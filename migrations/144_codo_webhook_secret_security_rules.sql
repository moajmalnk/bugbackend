-- =============================================================================
-- BugRicer Migration 144 — CODO: Webhook / secrets / prod config security
-- From Feezo (and similar SaaS) production incidents.
-- DEV-93..95 + QA Stress 48; strengthens DEV-24 / DEV-60 / DEV-61 / QA-24.
-- Aliases for analytics/export: sec_rule_webhook_auth, sec_rule_no_committed_secrets,
-- sec_rule_config_load_order, sec_rule_webhook_qa.
-- Idempotent (INSERT IGNORE + guarded UPDATEs). Safe to re-run.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_general_ci;

-- ── DEV-93: Incoming webhook shared-secret gate ─────────────────────────────
INSERT IGNORE INTO `codo_common_rules` (`phase`, `rule_key`, `title`, `subtitle`, `description`, `sort_order`, `is_active`) VALUES
('developer', 'dev_rule_93', 'Incoming Webhook Shared-Secret Gate', 'Rule 93',
 'Incoming webhooks and machine-to-machine endpoints that mutate tenant state (suspend, activate, billing, role changes) must require a shared secret before any database write. Read the secret from a header such as X-Webhook-Secret or X-Feezo-Webhook-Secret. Compare with hash_equals against the env/config secret. Missing or wrong secret → 403 before any DB write. Unconfigured/empty secret → 503 (fail closed). Live verify: no secret → 403; correct secret → success. Never leave these endpoints open to unauthenticated POSTs. Frontend note: public browser bundles must never hardcode the webhook secret; only trusted server-to-server callers send it from env.\n\nMalayalam: Tenant state മാറ്റുന്ന incoming webhook/M2M എൻഡ്‌പോയിന്റുകൾക്ക് DB write-ന് മുമ്പ് shared secret നിർബന്ധം. Header (X-Webhook-Secret / X-Feezo-Webhook-Secret) env secret-നോട് hash_equals. തെറ്റ്/ഇല്ല → 403; secret configure ചെയ്തിട്ടില്ല → 503 (fail closed). Live: secret ഇല്ലാതെ 403; ശരിയായ secret-ോടെ success. Public frontend-ൽ secret hardcode ചെയ്യരുത്.',
 93, 1);

-- ── DEV-94: No live secrets in committed config / docs ───────────────────────
INSERT IGNORE INTO `codo_common_rules` (`phase`, `rule_key`, `title`, `subtitle`, `description`, `sort_order`, `is_active`) VALUES
('developer', 'dev_rule_94', 'No Live Secrets in Committed Config or Docs', 'Rule 94',
 'Never commit real secrets in config.php, README, docs, example files, or any git-tracked path. Committed config and examples must use placeholders only (CHANGE_ME, YOUR_SECRET_HERE). Real secrets belong only in gitignored config.local.php or .env. README must never contain live passwords — placeholders and “set after deploy” only. After any secret exposure: rotate DB password, JWT secret, payment keys, AI keys, and admin password immediately. Complements Rule 24.\n\nMalayalam: config.php, README, docs, git-tracked ഫയലുകളിൽ യഥാർത്ഥ secrets commit ചെയ്യരുത്. Placeholders മാത്രം; യഥാർത്ഥ secrets gitignored config.local.php അല്ലെങ്കിൽ .env-ൽ മാത്രം. README-യിൽ live password വേണ്ട. Leak ആയാൽ DB, JWT, payment, AI, admin password ഉടൻ rotate ചെയ്യുക. Rule 24-ന് കൂടി.',
 94, 1);

-- ── DEV-95: Production config prefers local/env ──────────────────────────────
INSERT IGNORE INTO `codo_common_rules` (`phase`, `rule_key`, `title`, `subtitle`, `description`, `sort_order`, `is_active`) VALUES
('developer', 'dev_rule_95', 'Production Config Prefers Local/Env Over Templates', 'Rule 95',
 'Production must load config.local.php or environment variables first; committed template config is for structure/defaults only and must never win over local/env for secrets. Deploy checklist: confirm production is not running on CHANGE_ME JWT, empty webhook secret, or placeholder DB credentials. CORS in production must not rely on localhost-only origins for auth cookies when those origins are not needed. Refuse to boot or fail closed when critical secrets are still placeholders.\n\nMalayalam: Production-ൽ config.local.php / env ആദ്യം ലോഡ് ചെയ്യണം; committed template secrets-ന് മുകളിൽ നിൽക്കരുത്. Deploy checklist: CHANGE_ME JWT, ശൂന്യ webhook secret, placeholder DB credentials ഇല്ലെന്ന് ഉറപ്പാക്കുക. Production CORS localhost-only ആയിരിക്കരുത് (ആവശ്യമില്ലെങ്കിൽ). Critical secrets placeholder ആണെങ്കിൽ boot റിജക്ട് / fail closed.',
 95, 1);

-- ── QA Stress 48: Webhook / privileged endpoint auth regression ──────────────
INSERT IGNORE INTO `codo_common_rules` (`phase`, `rule_key`, `title`, `subtitle`, `description`, `sort_order`, `is_active`) VALUES
('tester', 'qa_webhook_privileged_auth', 'Webhook & Privileged Endpoint Auth Regression', 'QA Stress 48',
 'Mandatory DoD for incoming webhooks and other privileged machine endpoints that mutate tenant state. Curl or automated test: unauthenticated privileged POST → 403 (or 503 if secret unconfigured). Authenticated happy path with correct shared secret still works. Do not “test” status mutations (suspend/activate/billing) on real tenants — use a disposable test tenant only. Reject if any privileged webhook accepts POSTs without a secret.\n\nMalayalam: Tenant state മാറ്റുന്ന webhook/privileged endpoints-ന് DoD. Secret ഇല്ലാത്ത POST → 403 (secret configure ഇല്ലെങ്കിൽ 503). ശരിയായ secret-ോടെ happy path പാസ്. യഥാർത്ഥ tenant-ൽ suspend/activate “ടെസ്റ്റ്” ചെയ്യരുത് — disposable test tenant മാത്രം. Secret ഇല്ലാതെ POST സ്വീകരിച്ചാൽ reject.',
 48, 1);

-- Strengthen DEV-24: cover config.php / README / rotation after exposure
UPDATE `codo_common_rules`
SET `description` = 'All API keys and secrets must reside strictly in .env or gitignored config.local.php and be excluded via .gitignore. Never commit real secrets in config.php, README, docs, or example files — placeholders only. After any secret exposure, rotate DB, JWT, payment keys, AI keys, and admin passwords immediately (see also Rules 94–95).\n\nMalayalam: എല്ലാ API കീകളും സീക്രട്ടുകളും .env അല്ലെങ്കിൽ gitignored config.local.php-ൽ മാത്രം; .gitignore വഴി ഒഴിവാക്കുക. config.php / README / docs-ൽ യഥാർത്ഥ secrets commit ചെയ്യരുത് — placeholders മാത്രം. Leak ആയാൽ DB, JWT, payment, AI, admin password ഉടൻ rotate ചെയ്യുക (Rules 94–95 കൂടി).',
    `updated_at` = CURRENT_TIMESTAMP
WHERE `rule_key` = 'dev_rule_24';

-- Strengthen DEV-60: webhooks/cron are protected endpoints too
UPDATE `codo_common_rules`
SET `description` = 'Frontend permission hiding is not security. Every protected backend endpoint must independently verify the caller''s identity, role and access to the specific resource. Never trust hidden buttons, frontend roles, route visibility or client-side checks. Incoming webhooks, cron hooks, and other machine-to-machine endpoints that mutate tenant state also count as protected — they need a shared secret (or equivalent) before any write (see Rule 93).\n\nMalayalam: ഫ്രണ്ട്എൻഡിൽ ബട്ടൺ മറയ്ക്കുന്നത് സെക്യൂരിറ്റി അല്ല. ഓരോ സംരക്ഷിത ബാക്കെൻഡ് എൻഡ്‌പോയിന്റും യൂസറുടെ റോളും റിസോഴ്സ് ആക്സസും സ്വതന്ത്രമായി പരിശോധിക്കണം. Tenant state മാറ്റുന്ന webhook/cron/M2M endpoints-നും shared secret (Rule 93) നിർബന്ധം.',
    `updated_at` = CURRENT_TIMESTAMP
WHERE `rule_key` = 'dev_rule_60';

-- Strengthen DEV-61: load order + refuse placeholders in prod
UPDATE `codo_common_rules`
SET `description` = 'Development, staging and production must use separate databases, credentials, API endpoints, storage, secrets and third-party keys. Production must never accidentally point to development or test resources, and non-production must never write to production data. Production must prefer config.local.php / env over committed templates for secrets; refuse CHANGE_ME JWT, empty webhook secrets, or placeholder DB credentials in production (see Rule 95).\n\nMalayalam: ഡെവലപ്മെന്റ്, സ്റ്റേജിംഗ്, പ്രൊഡക്ഷൻ എന്നിവയ്ക്ക് വേറിട്ട ഡാറ്റാബേസ്, ക്രെഡൻഷ്യൽ, API എൻഡ്‌പോയിന്റ്, സ്റ്റോറേജ്, സീക്രട്ട്, തേർഡ്-പാർട്ടി കീകൾ വേണം. പ്രൊഡക്ഷൻ ഒരിക്കലും ടെസ്റ്റ് റിസോഴ്സുകൾ ഉപയോഗിക്കരുത്. Production secrets-ന് config.local.php / env മുൻഗണന; CHANGE_ME JWT / ശൂന്യ webhook secret / placeholder DB credentials റിജക്ട് (Rule 95).',
    `updated_at` = CURRENT_TIMESTAMP
WHERE `rule_key` = 'dev_rule_61';

-- Strengthen QA permission boundary: include unauthenticated webhooks
UPDATE `codo_common_rules`
SET `description` = 'Call every critical operation as an authorized user, an unauthorized user, a user with the wrong role and an expired session, including direct API calls. Also call privileged webhooks and machine endpoints without a shared secret and expect 403 (or 503 if unconfigured). Reject if the backend allows the action; hiding it in the frontend is not sufficient. For tenant status mutations, use a disposable test tenant only (see QA Stress 48).\n\nMalayalam: ഓരോ പ്രധാന ഓപ്പറേഷനും അനുമതിയുള്ള യൂസർ, അനുമതിയില്ലാത്ത യൂസർ, തെറ്റായ റോൾ, എക്സ്പയർ ആയ സെഷൻ എന്നിവ ഉപയോഗിച്ച് (നേരിട്ടുള്ള API കോൾ ഉൾപ്പെടെ) ടെസ്റ്റ് ചെയ്യുക. Privileged webhook-കൾ secret ഇല്ലാതെ വിളിച്ച് 403/503 പ്രതീക്ഷിക്കുക. ഫ്രണ്ട്എൻഡിൽ മറയ്ക്കുന്നത് മതിയാവില്ല. Tenant status mutations-ന് disposable test tenant മാത്രം (QA Stress 48).',
    `updated_at` = CURRENT_TIMESTAMP
WHERE `rule_key` = 'qa_permission_boundary';

INSERT IGNORE INTO `project_compliance_checks` (`project_id`, `phase`, `rule_key`, `verified`)
SELECT pc.`project_id`, 'developer', k.`rule_key`, 0
FROM `project_compliance` pc
JOIN `projects` p ON p.`id` = pc.`project_id`
CROSS JOIN (
  SELECT 'dev_rule_93' AS `rule_key` UNION ALL
  SELECT 'dev_rule_94' UNION ALL
  SELECT 'dev_rule_95'
) k
WHERE p.`status` NOT IN ('completed', 'release_ready', 'archived')
  AND pc.`pipeline_stage` <> 'admin_ready';

INSERT IGNORE INTO `project_compliance_checks` (`project_id`, `phase`, `rule_key`, `verified`)
SELECT pc.`project_id`, 'tester', k.`rule_key`, 0
FROM `project_compliance` pc
JOIN `projects` p ON p.`id` = pc.`project_id`
CROSS JOIN (
  SELECT 'qa_webhook_privileged_auth' AS `rule_key`
) k
WHERE p.`status` NOT IN ('completed', 'release_ready', 'archived')
  AND pc.`pipeline_stage` <> 'admin_ready';
