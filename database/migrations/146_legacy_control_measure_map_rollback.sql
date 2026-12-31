-- =============================================================================
-- Rollback for Migration 146 — Legacy Security Control <-> Control Measure Map
-- Additive-only rollback: drops cm_legacy_control_measure_map without affecting
-- framework_controls, ce_control_library, cm_control_measure_map, or CE/OCE.
-- =============================================================================

DROP TABLE IF EXISTS `cm_legacy_control_measure_map`;
