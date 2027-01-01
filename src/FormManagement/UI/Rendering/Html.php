<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI\Rendering;

final class Html
{
    /** Escapes a value for HTML. Always use it before drawing dynamic content. */
    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
