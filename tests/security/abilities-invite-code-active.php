<?php
/**
 * Loaded after the addon-off checks. A function declaration in the test file itself would exist from the start.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

/**
 * Stand-in so the addon counts as active. The field class itself is not loaded.
 */
function ur_register_invite_code_field() {}
