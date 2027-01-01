<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI\Rendering;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Domain\FieldType;
use CeibaAse\FormManagement\Texts\FormTexts;

/** Draws one field of a form as HTML, by its type. */
final class FieldRenderer
{
    public function __construct(private readonly FormTexts $texts)
    {
    }

    /**
     * @param mixed $value  The stored value (NOT the masked sentinel)
     * @param bool  $isEdit Whether this is an edit form: a stored secret is then shown masked
     */
    public function render(FieldDefinition $field, mixed $value, bool $isEdit, ?string $error = null): string
    {
        $p = new FieldParts($field, $error);

        return match (true) {
            $field->type() === FieldType::CHECKBOX => $this->checkbox($field, $value, $p),
            $field->type() === FieldType::TEXTAREA => $this->textarea($field, $value, $p),
            $field->type() === FieldType::SELECT => $this->select($field, $value, $p),
            $field->isSensitive() && $isEdit && (string) $value !== '' => (new SensitiveFieldRenderer($this->texts))->render($field, (string) $value, $p),
            $field->type() === FieldType::PASSWORD => $this->password($field, $value, $p),
            default => $this->input($field, $value, $p),
        };
    }

    private function checkbox(FieldDefinition $field, mixed $value, FieldParts $p): string
    {
        $checkedValue = $value ?? $field->default();
        $isChecked = in_array($checkedValue, [true, 1, '1', 'on', 'true'], strict: false);
        $checkedHtml = $isChecked ? ' checked' : '';

        return (<<<HTML
            <div class="{$p->wrapperClass}" data-field="{$p->name}"{$p->condAttr}>
                <label class="ase-field__checkbox-label" for="{$p->id}">
                    <input
                        type="checkbox"
                        id="{$p->id}"
                        name="{$p->name}"
                        value="on"
                        class="ase-field__checkbox"
                        {$checkedHtml}
                    >
                    {$p->label}{$p->req}
                </label>
                {$p->help}
                {$p->errorHtml}
            </div>
        HTML);
    }

    private function textarea(FieldDefinition $field, mixed $value, FieldParts $p): string
    {
        $placeholder = Html::e($field->placeholder() ?? '');
        $required = $field->isRequired() ? ' required' : '';
        $textValue = Html::e((string) ($value ?? ''));

        return (<<<HTML
            <div class="{$p->wrapperClass}" data-field="{$p->name}"{$p->condAttr}>
                <label class="ase-field__label" for="{$p->id}">{$p->label}{$p->req}</label>
                <textarea
                    id="{$p->id}"
                    name="{$p->name}"
                    placeholder="{$placeholder}"
                    class="ase-field__input ase-field__textarea"
                    {$required}
                    autocomplete="off"
                >{$textValue}</textarea>
                {$p->help}
                {$p->errorHtml}
            </div>
        HTML);
    }

    private function select(FieldDefinition $field, mixed $value, FieldParts $p): string
    {
        $required = $field->isRequired() ? ' required' : '';
        $options = (array) ($field->validation()['enum'] ?? []);
        $opts = '';

        foreach ($options as $opt) {
            $optEsc = Html::e((string) $opt);
            $selected = ((string) $value === (string) $opt) ? ' selected' : '';
            $opts .= "<option value=\"{$optEsc}\"{$selected}>{$optEsc}</option>\n";
        }

        return (<<<HTML
            <div class="{$p->wrapperClass}" data-field="{$p->name}"{$p->condAttr}>
                <label class="ase-field__label" for="{$p->id}">{$p->label}{$p->req}</label>
                <select id="{$p->id}" name="{$p->name}" class="ase-field__select" {$required}>
                    {$opts}
                </select>
                {$p->help}
                {$p->errorHtml}
            </div>
        HTML);
    }

    private function password(FieldDefinition $field, mixed $value, FieldParts $p): string
    {
        $placeholder = Html::e($field->placeholder() ?? '');
        $required = $field->isRequired() ? ' required' : '';
        $inputValue = Html::e((string) ($value ?? ''));
        $show = Html::e($this->texts->form('show_password'));

        return (<<<HTML
            <div class="{$p->wrapperClass}" data-field="{$p->name}"{$p->condAttr}>
                <label class="ase-field__label" for="{$p->id}">{$p->label}{$p->req}</label>
                <div class="ase-input-group" data-ase-password-wrapper>
                    <div class="ase-input-group__content">
                        <input
                            type="password"
                            id="{$p->id}"
                            name="{$p->name}"
                            value="{$inputValue}"
                            placeholder="{$placeholder}"
                            class="ase-field__input ase-input-group__input"
                            {$required}
                            autocomplete="new-password"
                        >
                    </div>
                    <div class="ase-input-group__actions">
                        <button type="button" class="ase-field__icon-btn"
                                data-ase-password-toggle
                                title="{$show}" aria-label="{$show}">
                        </button>
                    </div>
                </div>
                {$p->help}
                {$p->errorHtml}
            </div>
        HTML);
    }

    private function input(FieldDefinition $field, mixed $value, FieldParts $p): string
    {
        $type = Html::e($field->type()->value);
        $placeholder = Html::e($field->placeholder() ?? '');
        $required = $field->isRequired() ? ' required' : '';
        $maxLen = '';

        if (isset($field->validation()['maxLength'])) {
            $maxLen = ' maxlength="' . (int) $field->validation()['maxLength'] . '"';
        }

        $inputValue = Html::e((string) ($value ?? ''));

        return (<<<HTML
            <div class="{$p->wrapperClass}" data-field="{$p->name}"{$p->condAttr}>
                <label class="ase-field__label" for="{$p->id}">{$p->label}{$p->req}</label>
                <input
                    type="{$type}"
                    id="{$p->id}"
                    name="{$p->name}"
                    value="{$inputValue}"
                    placeholder="{$placeholder}"
                    class="ase-field__input"
                    {$required}{$maxLen}
                    autocomplete="off"
                >
                {$p->help}
                {$p->errorHtml}
            </div>
        HTML);
    }
}
