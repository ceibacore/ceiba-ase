<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI;

use CeibaAse\FormManagement\Domain\GatewayFormDefinitionInterface;
use CeibaAse\FormManagement\Texts\FormTexts;

/** The gateway form when the provider has no template of its own. */
final class DefaultFormView extends AbstractFormManager
{
    private function __construct()
    {
    }

    public static function render(
        GatewayFormDefinitionInterface $def,
        array $values,
        array $errors,
        string $csrfToken,
        array $attrs,
        bool $isEdit,
        FormTexts $texts,
    ): string {
        $provider = self::e($def->provider());
        $action = self::e($attrs['action'] ?? '');
        $method = self::e($attrs['method'] ?? 'POST');
        $class = self::e($attrs['class'] ?? 'ase-gateway-form');
        $id = self::e($attrs['id'] ?? "ase-form-{$provider}");

        $extraAttr = self::buildExtraAttributes($attrs, ['action', 'method', 'class', 'id']);

        // Bucket fields into groups vs. ungrouped
        $groups = $def->groups();
        $groupedFields = [];
        $ungrouped = [];

        foreach ($def->fields() as $field) {
            $grp = $field->group();
            if ($grp !== null) {
                $groupedFields[$grp][] = $field;
            } else {
                $ungrouped[] = $field;
            }
        }

        $enable = isset($values['is_active']) ? (bool) $values['is_active'] : false;

        usort($groups, fn($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));

        ob_start();
        ?>
        <form id="<?= $id ?>" method="<?= $method ?>" action="<?= $action ?>" class="<?= $class ?>"
            data-ase-gateway-form="<?= $provider ?>" <?= $extraAttr ?> novalidate>
            <input type="hidden" name="_token" value="<?= self::e($csrfToken) ?>">
            <input type="hidden" name="_provider" value="<?= $provider ?>">

            <?php foreach ($groups as $group): ?>
                <?php $gFields = $groupedFields[$group['id']] ?? []; ?>
                <?php if (!empty($gFields)): ?>
                    <fieldset class="ase-form-group" data-group="<?= self::e($group['id']) ?>">
                        <legend class="ase-form-group__title"><?= self::e($group['title']) ?></legend>
                        <?php foreach ($gFields as $field): ?>
                            <?= self::renderField(
                                $field,
                                $values[$field->name()] ?? null,
                                $isEdit,
                                $errors[$field->name()] ?? null,
                                $texts
                            ) ?>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if (!empty($ungrouped)): ?>
                <div class="ase-form-fields">
                    <?php foreach ($ungrouped as $field): ?>
                        <?= self::renderField(
                            $field,
                            $values[$field->name()] ?? null,
                            $isEdit,
                            $errors[$field->name()] ?? null,
                                $texts
                        ) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="ase-form-fields ase-form-fields--system">
                <div class="ase-field ase-field--system">
                    <label class="ase-field__checkbox-label">
                        <input type="checkbox" name="is_active" class="ase-field__checkbox" <?= $enable ? 'checked' : '' ?>>
                        <?= self::e($texts->form('enable')) ?>
                    </label>
                </div>
            </div>

            <div class="ase-form-actions">
                <button type="submit" class="ase-btn ase-btn--primary">
                    <?= self::e($texts->form($isEdit ? 'update' : 'save')) ?>
                </button>
            </div>
        </form>
        <?= self::injectJsOnce() ?>
        <?php
        return (string) ob_get_clean();
    }
}
