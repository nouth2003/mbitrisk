<?php

class ContextPromptBuilder
{
    public static function build(): string
    {
        write_debug_log("CORE: FUNCTION[generate_anthropic_message_context]");

        $context_parameters = get_artificial_intelligence_context_parameter_array();

        $db = db_open();

        $stmt = $db->prepare("SELECT name, value FROM `settings` WHERE name like 'ai_context_%';");
        $stmt->execute();
        $settings_table = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $settings = [];
        foreach ($settings_table as $setting) {
            $settings[$setting['name']] = $setting['value'];
        }

        db_close($db);

        $content = '';

        foreach ($context_parameters as $key => $value) {
            $setting_name = 'ai_context_' . $key;

            if (array_key_exists($setting_name, $settings)) {
                $question = 'Question: ' . $context_parameters[$key]['question'];
                $answer = 'Answer: ' . $settings[$setting_name];

                $content .= "\n" . $question . "\n";
                $content .= $answer . "\n";
            }
        }

        if (ce_ai_debug_context_enabled()) {
            write_debug_log($content);
        }

        return $content;
    }
}
