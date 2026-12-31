--
-- Rollback for migration 140.
--
-- WARNING: export rbac_scope_audit before dropping it if the RBAC change
-- evidence must be retained.

DROP TABLE IF EXISTS rbac_scope_audit;
