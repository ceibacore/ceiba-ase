<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\UI;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Domain\GatewayFormDefinitionInterface;
use CeibaAse\FormManagement\Texts\FormTexts;
use CeibaAse\FormManagement\UI\Rendering\FieldRenderer;
use CeibaAse\FormManagement\UI\Rendering\Html;

/**
 * Reusable base of the ASE form managers: a signed CSRF token that needs no session, escaping, field drawing, custom PHP
 * templates, and the script and styles of the forms. Subclasses add their own renderForm(), processSubmission(), and so on,
 * and stay non-instantiable, like this one.
 */
abstract class AbstractFormManager
{
    /**
     * Tracks whether the AseFormManager.js block has already been emitted
     * on this request/page so it is never duplicated.
     */
    private static bool $jsInjected = false;

    /** Non-instantiable. */
    private function __construct()
    {
    }

    // CSRF — Stateless HMAC token (works without framework sessions)

    /**
     * Generate a signed CSRF token valid for 1 hour.
     *
     * Token format (base64url-encoded):  userId|action|expires|hmac
     *
     * @param string $userId  Identifies the user; used in HMAC validation
     * @param string $action  Scopes the token (e.g. "gateway:stripe")
     */
    public static function generateCsrfToken(string $userId, string $action): string
    {
        $expires = time() + 3600;
        $payload = implode('|', [$userId, $action, $expires]);
        $hmac = hash_hmac('sha256', $payload, self::csrfSecret());

        return base64_encode($payload . '|' . $hmac);
    }

    /**
     * Validate a CSRF token.
     *
     * Returns false (does NOT throw) — callers decide the error response
     * (redirect, 403, JSON, etc.).
     */
    public static function validateCsrfToken(
        string $token,
        string $userId,
        string $action,
    ): bool {
        $decoded = base64_decode($token, strict: true);
        if ($decoded === false) {
            return false;
        }

        $parts = explode('|', $decoded, 4);
        if (count($parts) !== 4) {
            return false;
        }

        [$tUser, $tAction, $expires, $hmac] = $parts;

        if ((int) $expires < time()) {
            return false; // expired
        }

        if ($tUser !== $userId || $tAction !== $action) {
            return false; // mismatch
        }

        $payload = implode('|', [$tUser, $tAction, $expires]);
        $expected = hash_hmac('sha256', $payload, self::csrfSecret());

        return hash_equals($expected, $hmac); // timing-safe comparison
    }

    // Field rendering — Generic HTML renderer shared by all form managers

    /**
     * Render a custom PHP template, injecting a standard set of variables.
     *
     * Templates receive:
     *   $definition     GatewayFormDefinitionInterface
     *   $fields         FieldDefinition[]
     *   $groups         array[]
     *   $values         array  (possibly masked, keyed by field name)
     *   $csrfToken      string
     *   $formAttributes array
     *   $isEdit         bool
     *   $provider       string
     */
    protected static function renderCustomTemplate(
        string $templatePath,
        GatewayFormDefinitionInterface $definition,
        array $values,
        string $csrfToken,
        array $formAttributes = [],
    ): string {
        if (!is_file($templatePath) || !is_readable($templatePath)) {
            throw new \InvalidArgumentException(
                "Template not found or not readable: {$templatePath}"
            );
        }

        // Variables available inside the template file
        $fields = $definition->fields();
        $groups = $definition->groups();
        $provider = $definition->provider();
        $isEdit = !empty(array_filter($values));

        ob_start();
        include $templatePath;

        return (string) ob_get_clean();
    }

    /** Draws one field. Without texts, the words of the form itself are in English. */
    protected static function renderField(FieldDefinition $field, mixed $value, bool $isEdit, ?string $error = null, ?FormTexts $texts = null): string
    {
        return (new FieldRenderer($texts ?? new FormTexts()))->render($field, $value, $isEdit, $error);
    }

    /** The script and the styles of the forms, only once per request. */
    protected static function injectJsOnce(): string
    {
        if (self::$jsInjected) {
            return '';
        }
        self::$jsInjected = true;

        $jsPath = __DIR__ . '/Assets/AseFormManager.js';
        $js = is_readable($jsPath) ? file_get_contents($jsPath) : '';
        $cssPath = __DIR__ . '/Assets/ase-forms.css';
        $css = is_readable($cssPath) ? rtrim((string) file_get_contents($cssPath), "\n") : '';

        return (<<<HTML
            <style id="ase-form-styles">{$css}</style>
            <script id="ase-form-manager-js">{$js}</script>
        HTML);
    }

    /**
     * Build the extra HTML attribute string from a key-value map.
     * Known structural attributes (action, method, class, id) are skipped.
     *
     * @param  array    $attrs        Full attribute map
     * @param  string[] $skip         Keys to exclude
     * @return string   Space-prefixed attribute string, e.g. ' data-foo="bar"'
     */
    protected static function buildExtraAttributes(array $attrs, array $skip = []): string
    {
        $extra = '';
        foreach ($attrs as $k => $v) {
            if (!in_array($k, $skip, strict: true)) {
                $extra .= ' ' . self::e($k) . '="' . self::e((string) $v) . '"';
            }
        }
        return $extra;
    }

    // Helpers

    /** Escapes a value for HTML. Use it before drawing anything dynamic. */
    protected static function e(string $value): string
    {
        return Html::e($value);
    }

    /**
     * Resolve the CSRF secret from environment variables.
     * Priority: GATEWAY_CSRF_SECRET → GATEWAY_SERVICE_SECRET
     *
     * @throws \RuntimeException if no secret is configured
     */
    private static function csrfSecret(): string
    {
        $secret = (string) \CeibaAse\Shared\Infrastructure\AseConfig::get('GATEWAY_CSRF_SECRET', '');
        if ($secret === '') {
            $secret = (string) \CeibaAse\Shared\Infrastructure\AseConfig::get('GATEWAY_SERVICE_SECRET', '');
        }
        if ($secret === '') {
            throw new \RuntimeException(
                'GATEWAY_CSRF_SECRET (or GATEWAY_SERVICE_SECRET) environment variable is not set.'
            );
        }

        return $secret;
    }
}
