<?php

class HtmlResponseParser
{
    private const ALLOWED_TAGS = '<p><ul><ol><li><b><i><strong><em><br><table><thead><tbody><tr><td><th><h3><h4><h5><div>';

    public static function sanitizeForDisplay(?string $html): string
    {
        if ($html === null || $html === false || $html === '') {
            return '';
        }

        $html = (string) $html;

        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html);
        $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $html);
        $html = preg_replace('/<iframe\b[^>]*>.*?<\/iframe>/is', '', $html);
        $html = preg_replace('/<object\b[^>]*>.*?<\/object>/is', '', $html);
        $html = preg_replace('/<iframe\b[^>]*\/?>/is', '', $html);
        $html = preg_replace('/<object\b[^>]*\/?>/is', '', $html);

        $html = strip_tags($html, self::ALLOWED_TAGS);

        $html = preg_replace_callback(
            '/<([a-z][a-z0-9]*)\b([^>]*)>/i',
            function (array $matches): string {
                $tag = strtolower($matches[1]);
                $classAttr = '';

                if (preg_match('/\sclass\s*=\s*("|\')([^"\']*)\1/i', $matches[2], $classMatch)) {
                    $safeClasses = self::filterClassAttribute($classMatch[2]);
                    if ($safeClasses !== '') {
                        $classAttr = ' class="' . $safeClasses . '"';
                    }
                }

                return '<' . $tag . $classAttr . '>';
            },
            $html
        );

        return $html;
    }

    private static function filterClassAttribute(string $classValue): string
    {
        $classes = preg_split('/\s+/', trim($classValue));
        $safe = [];

        foreach ($classes as $className) {
            if ($className === '') {
                continue;
            }

            if (self::isAllowedClassToken($className)) {
                $safe[] = $className;
            }
        }

        return implode(' ', $safe);
    }

    private static function isAllowedClassToken(string $className): bool
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $className)) {
            return false;
        }

        if (preg_match('/^(row|col(-|$)|position-|data-)/i', $className)) {
            return false;
        }

        return (bool) preg_match('/^(ai-|table(?:-|$))/', $className);
    }
}
