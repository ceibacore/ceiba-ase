<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Domain\FieldType;
use CeibaAse\FormManagement\Infrastructure\GatewayFormRegistry;
use CeibaAse\FormManagement\Texts\FormTexts;

/** Checks the fields of a submitted gateway form and joins them with what is stored. */
final class SubmissionValidator
{
    public function __construct(private readonly FormTexts $texts)
    {
    }

    /**
     * @return array{credentials: array, is_active: bool}
     *
     * @throws GatewayFormException
     */
    public function validate(string $provider, array $postData, array $existing): array
    {
        $def = $this->texts->localize(GatewayFormRegistry::get($provider));
        $errors = [];
        $clean = [];

        // 2. Field-by-field validation
        foreach ($def->fields() as $field) {
            $name = $field->name();
            $value = $postData[$name] ?? null;

            // Normalize checkbox: 'on'/'1'/true → true, absent → false
            if ($field->type() === FieldType::CHECKBOX) {
                $clean[$name] = in_array($value, ['on', '1', 'true', 1, true], strict: false);
                continue;
            }

            // Sensitive field: empty submit input = keep existing (new UX: no sentinel needed)
            if ($field->isSensitive()) {
                $submitted = trim((string) $value);
                if ($submitted === '') {
                    $clean[$name] = $existing[$name] ?? '';
                    if ($field->isRequired() && empty($clean[$name])) {
                        $errors[$name] = $this->say('required', $field);
                    }
                    continue;
                }
                $value = $submitted;
            }

            $value = trim((string) $value);

            // Required check
            if ($field->isRequired() && $value === '') {
                $errors[$name] = $this->say('required', $field);
                continue;
            }

            // Skip further validation on empty optional fields
            if ($value === '') {
                $clean[$name] = '';
                continue;
            }

            $rules = $field->validation();

            // Pattern validation
            if (!empty($rules['pattern'])) {
                $regex = '/' . str_replace('/', '\/', $rules['pattern']) . '/';
                if (preg_match($regex, $value) !== 1) {
                    $errors[$name] = $this->say('format', $field);
                    continue;
                }
            }

            // Length validation
            $len = mb_strlen($value);
            if (isset($rules['minLength']) && $len < (int) $rules['minLength']) {
                $errors[$name] = $this->say('min', $field, $rules['minLength']);
                continue;
            }
            if (isset($rules['maxLength']) && $len > (int) $rules['maxLength']) {
                $errors[$name] = $this->say('max', $field, $rules['maxLength']);
                continue;
            }

            // Enum validation (SELECT)
            if (!empty($rules['enum']) && !in_array($value, (array) $rules['enum'], strict: true)) {
                $errors[$name] = $this->say('choice', $field);
                continue;
            }

            $clean[$name] = $value;
        }

        if (!empty($errors)) {
            throw new GatewayFormException(
                $this->texts->form('failed') . ' ' . implode(' ', $errors),
                $errors,
            );
        }

        // 3. Resolve is_active — absent checkbox = unchecked = false
        $isActive = $existing['is_active'] ?? true;
        if (isset($postData['is_active'])) {
            $isActive = in_array($postData['is_active'], ['on', '1', 'true', 1, true], strict: false);
        } elseif (isset($postData['_token'])) {
            $isActive = false;
        }

        // 4. Strict activation rule: Cannot activate gateway if not configured
        if ($isActive) {
            $isConfigured = true;
            foreach ($def->fields() as $field) {
                if ($field->isRequired()) {
                    $val = $clean[$field->name()] ?? '';
                    if ($val === '') {
                        $isConfigured = false;
                        break;
                    }
                }
            }
            if (!$isConfigured) {
                throw new GatewayFormException(
                    $this->texts->form('activate', ['gateway' => $provider]),
                    ['is_active' => $this->texts->form('activate_field')]
                );
            }
        }

        return [
            'credentials' => $clean,
            'is_active' => $isActive,
        ];
    }

    private function say(string $key, FieldDefinition $field, int|string $count = ''): string
    {
        return $this->texts->form($key, ['field' => $field->label(), 'count' => $count]);
    }
}
