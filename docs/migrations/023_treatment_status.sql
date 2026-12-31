-- Treatment lifecycle status (20260726-001)
ALTER TABLE `mitigations`
    ADD COLUMN IF NOT EXISTS `treatment_status` ENUM('draft','planned','in_progress','completed','cancelled')
        NOT NULL DEFAULT 'draft' AFTER `treatment_transfer_party`;
