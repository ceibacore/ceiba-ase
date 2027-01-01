<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Infrastructure\GatewayFormRegistry;
use CeibaAse\FormManagement\Texts\FormTexts;

/**
 * GatewayFormManager — Gateway configuration form handler.
 *
 * Resolves the gateway in GatewayFormRegistry, draws its form, checks what is submitted (SubmissionValidator) and masks the
 * stored secrets. A provider can have its own PHP template.
 *
 * Typical usage:
 *
 *   $csrf = GatewayFormManager::generateCsrfToken($userId, 'gateway:stripe');
 *   echo GatewayFormManager::renderForm('stripe', $existingCredentials, $csrf);
 *
 *   $result = GatewayFormManager::processSubmission(
 *       provider:  'stripe',
 *       postData:  $_POST,
 *       csrfToken: $_POST['_token'] ?? '',
 *       userId:    $userId,
 *       existing:  $existingCredentials,
 *   );
 *   // $result = ['credentials' => [...], 'is_active' => bool]
 */
final class GatewayFormManager extends AbstractFormManager
{
    /**
     * Sentinel used by maskCredentials() for custom PHP templates.
     * The default HTML renderer no longer relies on this — sensitive fields
     * display a partial mask widget instead of an empty placeholder.
     */
    private const MASKED_SENTINEL = '__MASKED__';

    /** @var array<string, string> provider => absolute path to custom PHP template */
    private static array $templates = [];

    private function __construct()
    {
    }

    // =========================================================================
    // Schema — JSON-serializable field definitions
    // =========================================================================

    /**
     * Return the JSON-serializable schema for a given provider.
     * Safe to expose as an API endpoint for a JS-driven UI.
     *
     * @return array{provider:string, label:string, version:string, groups:array[], fields:array[]}
     */
    public static function getFormSchema(string $provider, ?string $locale = null): array
    {
        $def = (new FormTexts($locale))->localize(GatewayFormRegistry::get($provider));

        return [
            'provider' => $def->provider(),
            'label' => $def->label(),
            'version' => $def->version(),
            'groups' => $def->groups(),
            'fields' => array_map(fn(FieldDefinition $f) => $f->toArray(), $def->fields()),
        ];
    }

    // =========================================================================
    // Rendering — Server-side HTML
    // =========================================================================

    /**
     * Render the gateway configuration form as an HTML string.
     *
     * @param string $provider    Gateway slug ('stripe', 'paypal', …)
     * @param array  $values      Existing credentials OR old input from a failed submission.
     * @param array  $errors      Validation errors mapped by field name.
     * @param string $csrfToken   Token from generateCsrfToken()
     * @param array  $attrs       Extra HTML attributes for <form>
     * @param bool   $isEdit      Whether we are editing an existing record (enables masking).
     * @param ?string $locale     'es' or 'en'. Without it each form keeps the words of its definition.
     *
     * @return string Complete HTML fragment.
     */
    public static function renderForm(
        string $provider,
        array $values = [],
        array $errors = [],
        string $csrfToken = '',
        array $attrs = [],
        bool $isEdit = false,
        ?string $locale = null,
    ): string {
        $texts = new FormTexts($locale);
        $def = $texts->localize(GatewayFormRegistry::get($provider));

        $template = self::$templates[$provider] ?? null;
        if ($template !== null) {
            // Custom templates still receive the masked version for backward compat
            $masked = $isEdit ? self::maskCredentials($provider, $values) : $values;
            return self::renderCustomTemplate($template, $def, $masked, $csrfToken, $attrs);
        }

        // Default renderer receives actual values — renderField() handles masking UX
        return DefaultFormView::render($def, $values, $errors, $csrfToken, $attrs, $isEdit, $texts);
    }

    // =========================================================================
    // Submission — Validate, sanitize, merge with existing
    // =========================================================================

    /**
     * Process a form submission.
     *
     * 1. Validates CSRF token.
     * 2. Validates each field per its FieldDefinition rules.
     * 3. Merges with existing credentials (preserves sensitive values when empty).
     * 4. Resolves the `is_active` flag from POST data.
     *
     * Does NOT persist — the caller (or a domain event listener) decides what to do.
     *
     * @param string $provider  Gateway slug
     * @param array  $postData  Raw $_POST data
     * @param string $csrfToken Token from the hidden form field
     * @param string $userId    User ID for CSRF validation
     * @param array  $existing  Existing decrypted credentials. Pass [] for new gateways.
     * @param ?string $locale   Language of the errors, as in renderForm().
     *
     * @return array{credentials: array, is_active: bool}
     *
     * @throws GatewayFormException On CSRF failure or field validation errors
     */
    public static function processSubmission(
        string $provider,
        array $postData,
        string $csrfToken,
        string $userId,
        array $existing = [],
        ?string $locale = null,
    ): array {
        $texts = new FormTexts($locale);

        // 1. CSRF
        $action = "gateway:{$provider}";
        if (!self::validateCsrfToken($csrfToken, $userId, $action)) {
            throw new GatewayFormException(
                $texts->form('expired')
            );
        }

        return (new SubmissionValidator($texts))->validate($provider, $postData, $existing);
    }

    // =========================================================================
    // Credential masking
    // =========================================================================

    /**
     * Return credentials with sensitive fields replaced by the masked sentinel.
     * Non-sensitive fields are returned as-is.
     */
    public static function maskCredentials(string $provider, array $credentials): array
    {
        $def = GatewayFormRegistry::get($provider);
        $masked = $credentials;

        foreach ($def->fields() as $field) {
            $name = $field->name();
            if ($field->isSensitive() && isset($masked[$name]) && $masked[$name] !== '') {
                $masked[$name] = self::MASKED_SENTINEL;
            }
        }

        return $masked;
    }

    // =========================================================================
    // Custom template registry
    // =========================================================================

    /**
     * Register a custom PHP template for a specific provider.
     *
     * The template receives the variables documented in AbstractFormManager::renderCustomTemplate().
     */
    public static function registerTemplate(string $provider, string $absolutePath): void
    {
        if (!is_file($absolutePath)) {
            throw new \InvalidArgumentException(
                "Template file does not exist: {$absolutePath}"
            );
        }

        self::$templates[$provider] = $absolutePath;
    }
}
