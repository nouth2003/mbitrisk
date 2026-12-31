-- Strategy guard DB triggers (20260727-001). Applied via upgrade.php / strategy_guard_install_db_triggers().

-- risk_scoring: freeze target L/I for accept/transfer; force min for avoid
-- risk_control_effectiveness: block planned rows when strategy != mitigate

-- See includes/risk_strategy_guard.php :: strategy_guard_install_db_triggers()
