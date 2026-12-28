import { expect, test } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { readFile } from "node:fs/promises";
import path from "node:path";

const root = path.resolve(__dirname, "../../..");

/**
 * #1677 — close (x) must dismiss the ThemeGrill SDK feedback modal without
 * following the plugins-list Deactivate URL. Asserted against source so CI
 * does not need the SDK modal bootstrapped in Playground.
 */
test.describe("deactivation popup close @fresh", () => {
	test("X dismisses without navigating to the deactivate URL @fresh @admin", async () => {
		const js = await readFile(
			path.join(root, "assets/js/admin/urm-deactivation-popup.js"),
			"utf8",
		);

		expect(js, "close handler must preventDefault").toMatch(
			/\$close\.on\(\s*["']click["']\s*,\s*function\s*\(\s*e\s*\)\s*\{[\s\S]*?e\.preventDefault\(\)/,
		);
		expect(
			js,
			"close handler must not assign window.location from the Deactivate link",
		).not.toMatch(/window\.location\.href\s*=\s*\$target/);
		expect(js, "close must only toggle modal/body classes").toMatch(
			/\$popup\.removeClass\(\s*["']active["']\s*\)/,
		);
	});

	test("popupId is localised from the plugin folder slug @fresh @admin", async () => {
		const php = await readFile(
			path.join(root, "includes/admin/class-ur-sdk-deactivation-feedback.php"),
			"utf8",
		);

		expect(php).toMatch(/'popupId'\s*=>\s*\$this->plugin_slug\s*\.\s*'_uninstall_feedback_popup'/);
		expect(php).toMatch(
			/\$this->product_key\s*\.\s*'_feedback_deactivate_button_submit'/,
		);
	});

	/**
	 * pro#1950 & pro#2110 — Loader::$labels is shared by every ThemeGrill SDK product.
	 * Exercises UR_SDK_Deactivation_Feedback at runtime to verify:
	 * 1. Loading the class (and running any init hooks) does not mutate Loader::$labels.
	 * 2. deactivate_options() applies URM's heading and merges URM's options while keeping other keys (e.g. id6).
	 * 3. The disclosure-labels filter restores the exact prior Loader::$labels (and unsets keys that were absent).
	 * 4. The admin_head fallback restores Loader::$labels if the disclosure filter does not fire.
	 */
	test("URM scopes SDK uninstall label overrides to its own popup render @fresh @admin", async () => {
		const classFile = path.join(root, "includes/admin/class-ur-sdk-deactivation-feedback.php");
		const phpScript = [
			"namespace ThemeGrillSDK {",
			"  class Loader {",
			"    public static $labels = array(",
			"      'uninstall' => array(",
			"        'heading_plugin' => \"What's wrong?\",",
			"        'options' => array(",
			"          'id3'   => array('title' => 'I found a better plugin', 'placeholder' => \"What's the plugin's name?\"),",
			"          'id4'   => array('title' => 'I could not get the plugin to work', 'placeholder' => 'What problem are you experiencing?'),",
			"          'id5'   => array('title' => 'I no longer need the plugin', 'placeholder' => 'If you could improve one thing about our product, what would it be?'),",
			"          'id6'   => array('title' => \"It's a temporary deactivation. I'm just debugging an issue.\", 'placeholder' => 'What problem are you experiencing?'),",
			"          'id999' => array('title' => 'Other', 'placeholder' => 'What can we do better?'),",
			"        ),",
			"      ),",
			"    );",
			"  }",
			"}",
			"namespace {",
			"  define('ABSPATH', __DIR__ . '/');",
			"  define('UR_PLUGIN_BASENAME', 'user-registration/user-registration.php');",
			"  $hooks = array('filter' => array(), 'action' => array());",
			"  function __($text) { return $text; }",
			"  function add_filter($tag, $cb, $prio = 10) { global $hooks; $hooks['filter'][$tag][] = $cb; }",
			"  function add_action($tag, $cb, $prio = 10) { global $hooks; $hooks['action'][$tag][] = $cb; }",
			"  require $argv[1];",
			"  $baseline = \\ThemeGrillSDK\\Loader::$labels;",
			"  foreach ($hooks['action']['init'] ?? array() as $cb) { call_user_func($cb); }",
			"  $afterInit = \\ThemeGrillSDK\\Loader::$labels;",
			"  $options = array();",
			"  foreach ($hooks['filter']['user_registration_feedback_deactivate_options'] ?? array() as $cb) { $options = call_user_func($cb, $options); }",
			"  $duringRender = \\ThemeGrillSDK\\Loader::$labels;",
			"  $disclosure = array();",
			"  foreach ($hooks['filter']['user-registration_themeGrill_sdk_disclosure_content_labels'] ?? array() as $cb) { $disclosure = call_user_func($cb, $disclosure); }",
			"  $afterRestore = \\ThemeGrillSDK\\Loader::$labels;",
			"  \\ThemeGrillSDK\\Loader::$labels['uninstall'] = array();",
			"  foreach ($hooks['filter']['user_registration_feedback_deactivate_options'] ?? array() as $cb) { call_user_func($cb, array()); }",
			"  foreach ($hooks['filter']['user-registration_themeGrill_sdk_disclosure_content_labels'] ?? array() as $cb) { call_user_func($cb, array()); }",
			"  $afterUnsetRestore = \\ThemeGrillSDK\\Loader::$labels['uninstall'];",
			"  \\ThemeGrillSDK\\Loader::$labels = $baseline;",
			"  foreach ($hooks['filter']['user_registration_feedback_deactivate_options'] ?? array() as $cb) { call_user_func($cb, array()); }",
			"  foreach ($hooks['action']['admin_head'] ?? array() as $cb) { call_user_func($cb); }",
			"  $afterFallback = \\ThemeGrillSDK\\Loader::$labels;",
			"  echo json_encode(array(",
			"    'baseline' => $baseline,",
			"    'afterInit' => $afterInit,",
			"    'duringRender' => $duringRender,",
			"    'afterRestore' => $afterRestore,",
			"    'afterUnsetRestore' => $afterUnsetRestore,",
			"    'afterFallback' => $afterFallback,",
			"  ));",
			"}",
		].join("\n");

		const raw = execFileSync("php", ["-r", phpScript, classFile], { encoding: "utf8" });
		const result = JSON.parse(raw);

		expect(result.afterInit, "init must not mutate shared Loader::$labels").toEqual(result.baseline);
		expect(result.duringRender.uninstall.heading_plugin).toBe(
			"Why are you parting ways with the URM plugin?",
		);
		expect(result.duringRender.uninstall.options.id3.title).toBe("Found bugs or errors");
		expect(result.duringRender.uninstall.options.id4.title).toBe(
			"Too complex or confusing to use",
		);
		expect(
			result.duringRender.uninstall.options.id6.title,
			"other SDK products' option keys must stay merged, not replaced",
		).toBe("It's a temporary deactivation. I'm just debugging an issue.");
		expect(result.afterRestore, "disclosure filter must restore exact prior Loader::$labels").toEqual(
			result.baseline,
		);
		expect(
			result.afterUnsetRestore,
			"restore must unset keys that did not exist before URM rendered",
		).toEqual([]);
		expect(result.afterFallback, "admin_head fallback must restore Loader::$labels").toEqual(
			result.baseline,
		);
	});
});
