UPDATE invite_codes
SET status = 'active'
WHERE status = 'unused';
