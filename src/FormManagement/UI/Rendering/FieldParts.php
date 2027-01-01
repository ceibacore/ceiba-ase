<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI\Rendering;

use CeibaAse\FormManagement\Domain\FieldDefinition;

/** What every kind of field shares, already escaped for HTML. */
final class FieldParts
{
    public string $name;
    public string $id;
    public string $label;
    public string $help;
    public string $errorHtml;
    public string $req;
    public string $condAttr;
    public string $wrapperClass;

    public function __construct(FieldDefinition $field, ?string $error)
    {
        $this->name = Html::e($field->name());
        $this->id = 'ase_field_' . Html::e($field->name());
        $this->label = Html::e($field->label());
        $this->help = $field->helpText()
            ? '<p class="ase-field__help">' . Html::e($field->helpText()) . '</p>'
            : '';
        $this->errorHtml = $error
            ? '<p class="ase-field__error">' . Html::e($error) . '</p>'
            : '';
        $this->req = $field->isRequired() ? ' <span class="ase-required" aria-hidden="true">*</span>' : '';
        $this->condAttr = '';

        if ($field->condition() !== null) {
            $this->condAttr = ' data-condition="' . Html::e(json_encode($field->condition())) . '"';
        }

        $this->wrapperClass = 'ase-field';
        if ($field->condition() !== null) {
            $this->wrapperClass .= ' ase-field--conditional';
        }
        if ($error) {
            $this->wrapperClass .= ' ase-field--error';
        }
    }
}
