<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    /**
     * Vendor Risk Management (VRM) UI strings from global $lang (loaded via language_file()).
     */

    if (!function_exists('vrm_lang')) {
        function vrm_lang(string $key, string $fallback = ''): string
        {
            global $lang;
            if (!isset($lang) || !is_array($lang)) {
                return $fallback;
            }
            $v = $lang[$key] ?? null;

            return is_string($v) ? $v : $fallback;
        }
    }

    if (!function_exists('vrm_lang_esc')) {
        function vrm_lang_esc(string $key, string $fallback = ''): string
        {
            return htmlspecialchars(vrm_lang($key, $fallback), ENT_QUOTES, 'UTF-8');
        }
    }

    /**
     * Map stored VRM 5-level value (English) to localized label using existing $lang keys.
     */
    if (!function_exists('vrm_normative_level_display')) {
        function vrm_normative_level_display($stored): ?string
        {
            if ($stored === null || $stored === '') {
                return null;
            }
            $label = trim((string) $stored);
            if ($label === '') {
                return null;
            }
            $keyMap = [
                'Very Low' => 'VeryLow',
                'Low' => 'Low',
                'Medium' => 'Medium',
                'High' => 'High',
                'Very High' => 'VeryHigh',
            ];
            if (isset($keyMap[$label])) {
                $localized = vrm_lang($keyMap[$label], $label);

                return $localized !== '' ? $localized : $label;
            }

            return $label;
        }
    }

    /**
     * Risk template category definitions (stored value is English; labels are localized).
     *
     * @return list<array{value: string, label_key: string, desc_key: string, slug: string}>
     */
    if (!function_exists('vrm_risk_template_categories')) {
        function vrm_risk_template_categories(): array
        {
            require_once realpath(__DIR__ . '/vrm_template_categories.php');

            return vrm_risk_template_categories_list();
        }
    }

    /**
     * HTML <option> list for VRM 5-level impact/likelihood (values remain English for storage).
     */
    if (!function_exists('vrm_normative_level_options_html')) {
        function vrm_normative_level_options_html(string $emptyLabel, bool $includeEmpty = true, ?string $selected = null, bool $defaultMedium = false): string
        {
            global $escaper;
            $levels = ['Very Low', 'Low', 'Medium', 'High', 'Very High'];
            $html = '';
            if ($includeEmpty) {
                $html .= '<option value="">' . $escaper->escapeHtml($emptyLabel) . '</option>';
            }
            foreach ($levels as $level) {
                $isSelected = ($selected !== null && $selected === $level)
                    || ($selected === null && $defaultMedium && $level === 'Medium');
                $sel = $isSelected ? ' selected' : '';
                $html .= '<option value="' . $escaper->escapeHtml($level) . '"' . $sel . '>'
                    . $escaper->escapeHtml((string) vrm_normative_level_display($level)) . '</option>';
            }

            return $html;
        }
    }
