<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI\Rendering;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Texts\FormTexts;

/** Draws a secret that is already stored. */
final class SensitiveFieldRenderer
{
    public function __construct(private readonly FormTexts $texts)
    {
    }

    /**
     * Render the sensitive-field widget:
     *  · A read-only display showing a partial mask of the stored value
     *  · A hidden input (<value>) so JS can copy it to clipboard
     *  · Toggle (show/hide), Copy, and Change buttons
     *  · A collapsible editor for entering a replacement value
     *  · A hidden submit input (empty = keep existing; new value = update)
     *
     * The server NEVER re-sends the full value in a regular input,
     * so the existing credential is preserved unless the user explicitly changes it.
     */
    public function render(FieldDefinition $field, string $value, FieldParts $p): string
    {
        $partialMask = Html::e(self::partialMask($value));
        $fullValue = Html::e($value);
        $placeholder = Html::e($field->placeholder() ?? $this->texts->form('new_value'));
        $show = Html::e($this->texts->form('show_and_edit'));
        $copy = Html::e($this->texts->form('copy'));

        return (<<<HTML
            <div class="{$p->wrapperClass} ase-field--sensitive" data-field="{$p->name}"{$p->condAttr}>
                <label class="ase-field__label" for="{$p->id}">{$p->label}{$p->req}</label>

                <div class="ase-input-group" data-ase-sensitive="{$p->name}">

                    <!-- Hidden: stores the actual value so JS can copy/reveal it -->
                    <input type="hidden" data-ase-sensitive-value value="{$fullValue}">

                    <!-- Hidden submit input: empty = keep existing, filled = update -->
                    <input type="hidden" name="{$p->name}" value="" data-ase-sensitive-submit>

                    <div class="ase-input-group__content">
                        <!-- Read-only preview: Masked or Plain text -->
                        <div class="ase-sensitive__display" data-ase-sensitive-preview>
                            <span data-ase-sensitive-mask>{$partialMask}</span>
                            <span data-ase-sensitive-plain hidden>{$fullValue}</span>
                        </div>

                        <!-- Editor: Hidden until user clicks Edit (or reveals?) -->
                        <input
                            type="text"
                            id="{$p->id}"
                            class="ase-field__input ase-input-group__input ase-sensitive__new-value"
                            placeholder="{$placeholder}"
                            autocomplete="new-password"
                            hidden
                            data-ase-sensitive-new-input
                        >
                    </div>

                    <div class="ase-input-group__actions">
                        <button type="button" class="ase-field__icon-btn"
                                data-ase-sensitive-toggle
                                title="{$show}" aria-label="{$show}"></button>

                        <button type="button" class="ase-field__icon-btn"
                                data-ase-sensitive-copy
                                title="{$copy}" aria-label="{$copy}"></button>
                    </div>
                </div>

                {$p->help}
                {$p->errorHtml}
            </div>
        HTML);
    }

    /**
     * Compute a display mask that reveals a safe prefix and suffix of a value.
     *
     * Examples:
     *   'sk_test_abc123xyz'   → 'sk_test_••••••xyz'
     *   'whsec_shortvalue'    → 'whsec_•••••lue'
     *   'tiny'                → '••••'
     */
    private static function partialMask(string $value): string
    {
        $len = mb_strlen($value);

        if ($len <= 8) {
            return str_repeat('•', $len);
        }

        // Show up to 8 chars prefix (or 30% of length if shorter)
        $prefixLen = min(8, (int) round($len * 0.35));
        // Show last 3 chars as suffix
        $suffixLen = min(4, (int) round($len * 0.15));
        $dotCount = min(10, $len - $prefixLen - $suffixLen);

        return mb_substr($value, 0, $prefixLen)
            . str_repeat('•', $dotCount)
            . mb_substr($value, -$suffixLen);
    }
}
