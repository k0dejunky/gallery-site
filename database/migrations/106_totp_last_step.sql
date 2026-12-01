-- 106 TOTP replay protection.
--
-- A TOTP code is valid for one 30s step either side of now, so the same six
-- digits could be presented twice inside 90 seconds - a shoulder-surf, a
-- phish, or a code that leaked into a log. A step may only be spent once:
-- this records the step that completed a login, and a code at or below it is
-- refused. NULL means "never used" (and is also what re-enrolling resets it to).
ALTER TABLE users ADD COLUMN totp_last_step BIGINT UNSIGNED NULL DEFAULT NULL;
