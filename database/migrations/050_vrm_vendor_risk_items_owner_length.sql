-- Custom risk owner is stored as "Owner | Team: <name> | ETA: <time>".
-- Vietnamese team names routinely exceed the legacy varchar(100) limit and
-- fail INSERT under STRICT_TRANS_TABLES ("Failed to create custom risk").

ALTER TABLE vendor_risk_items
    MODIFY COLUMN owner VARCHAR(500) NULL DEFAULT NULL;
