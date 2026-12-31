<?php

function ce_ai_health_check(): array
{
    return [
        'provider' => AIConfigRepository::getActiveProvider(),
        'model' => AIConfigRepository::getModel(),
        'configured' => AIConfigRepository::hasApiKey(),
        'last_status' => (string) get_setting('ai_last_provider_status', 'unknown'),
    ];
}
