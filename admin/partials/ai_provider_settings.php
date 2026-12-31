<?php

global $lang, $escaper;

$display_key = '';
$display_model = AIConfigRepository::getModel();
$display_base_url = get_setting('ai_base_url', false, false);
if ($display_base_url === false) {
    $display_base_url = '';
}
$active_provider = AIConfigRepository::getActiveProvider();

if (isset($_POST['update_ai_provider_settings'])) {
    $provider = $_POST['ai_provider'] ?? 'anthropic';
    $api_key = $_POST['ai_api_key'] ?? ($_POST['anthropic_api_key'] ?? '');
    if ($api_key === '' && AIConfigRepository::hasApiKey()) {
        $api_key = AIConfigRepository::getApiKey();
    }
    $model = $_POST['ai_model'] ?? '';
    $base_url = $_POST['ai_base_url'] ?? '';

    $config = [
        'provider' => $provider,
        'api_key' => $api_key,
        'model' => $model,
        'base_url' => $base_url,
    ];

    $testConfig = $config;
    $connected = false;

    if ($api_key !== '') {
        $testResult = ce_ai_test_connection_result($api_key);
        $connected = ($testResult['status'] ?? '') === 'ok';
    }

    if ($connected) {
        $saveConfig = [
            'provider' => $provider,
            'model' => $model,
            'base_url' => $base_url,
        ];
        if (($_POST['ai_api_key'] ?? '') !== '' || !AIConfigRepository::hasApiKey()) {
            $saveConfig['api_key'] = $api_key;
        }
        AIConfigRepository::save($saveConfig);
        $active_provider = $provider;
        $display_model = $model;
        $display_base_url = $base_url;
    } else {
        echo "
        <div class='col'>
            <div class='alert alert-danger mb-0'>
                " . $escaper->escapeHtml($lang['AnthropicConnectionWarning']) . "
            </div>
        </div>";
        echo "</div><div class='row'>&nbsp</div><div class='row'>";
        $display_key = $api_key;
    }
}

if (isset($_POST['update_anthropic_api_key']) && !isset($_POST['update_ai_provider_settings'])) {
    if (isset($_POST['anthropic_api_key'])) {
        $display_key = $_POST['anthropic_api_key'];
        $connected = ce_ai_test_connection($_POST['anthropic_api_key']);

        if ($connected) {
            AIConfigRepository::save([
                'provider' => 'anthropic',
                'api_key' => $_POST['anthropic_api_key'],
            ]);
        } else {
            echo "
            <div class='col'>
                <div class='alert alert-danger mb-0'>
                    " . $escaper->escapeHtml($lang['AnthropicConnectionWarning']) . "
                </div>
            </div>";
            echo "</div><div class='row'>&nbsp</div><div class='row'>";
        }
    }
}

if (isset($_POST['reset_anthropic_api_key']) || isset($_POST['reset_ai_provider_settings'])) {
    AIConfigRepository::clearApiKey();
}

$stored_api_key = AIConfigRepository::getApiKey();
$has_api_key = AIConfigRepository::hasApiKey();

echo "
<div class='row'>
    <div class='col-12 mb-2'>
        <label>AI Provider</label>
        <select name='ai_provider' id='ai_provider' class='form-control'>
            <option value='anthropic'" . ($active_provider === 'anthropic' ? ' selected' : '') . ">Anthropic</option>
            <option value='openai_compatible'" . ($active_provider === 'openai_compatible' ? ' selected' : '') . ">OpenAI-compatible (Ollama / LM Studio / vLLM)</option>
        </select>
    </div>
    <div class='col-12 mb-2'>
        <label>API Key</label>
        <input name='ai_api_key' id='ai_api_key' type='password' class='form-control' value='" . ($has_api_key ? '' : $escaper->escapeHtml($display_key)) . "' placeholder='" . ($has_api_key ? '••••••••' : '') . "'/>
        <input type='hidden' name='anthropic_api_key' value='' />
    </div>
    <div class='col-12 mb-2'>
        <label>Model</label>
        <input name='ai_model' id='ai_model' class='form-control' value='" . $escaper->escapeHtml($display_model) . "'/>
    </div>
    <div class='col-12 mb-2'>
        <label>Base URL</label>
        <input name='ai_base_url' id='ai_base_url' class='form-control' value='" . $escaper->escapeHtml((string) $display_base_url) . "' placeholder='Leave empty for provider default'/>
    </div>
</div>
<div class='row mt-2'>";

if (!$has_api_key) {
    echo "
    <div class='col'>
        <button type='submit' name='update_ai_provider_settings' class='btn btn-submit'>" . $escaper->escapeHtml($lang['Submit']) . "</button>
    </div>";
} else {
    $connected = ce_ai_test_connection();

    if ($connected) {
        echo "
        <div class='col'>
            <div class='alert alert-success mb-0'>
                " . $escaper->escapeHtml($lang['AnthropicConnectionSuccess']) . "
            </div>
        </div>
        <div class='col'>
            <button type='submit' name='update_ai_provider_settings' class='btn btn-submit'>" . $escaper->escapeHtml($lang['Submit']) . "</button>
            <button type='submit' name='reset_ai_provider_settings' class='btn btn-submit'>" . $escaper->escapeHtml($lang['ResetAPIKey']) . "</button>
        </div>";
    } else {
        echo "
        <div class='col'>
            <div class='alert alert-danger mb-0'>
                " . $escaper->escapeHtml($lang['AnthropicConnectionWarning']) . "
            </div>
        </div>
        <div class='col'>
            <button type='submit' name='update_ai_provider_settings' class='btn btn-submit'>" . $escaper->escapeHtml($lang['Submit']) . "</button>
            <button type='submit' name='reset_ai_provider_settings' class='btn btn-submit'>" . $escaper->escapeHtml($lang['ResetAPIKey']) . "</button>
        </div>";
    }
}

echo "
</div>";
