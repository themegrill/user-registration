import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Admin AJAX handlers require a capability and escape output (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("admin-ajax-authorization-escaping", 14);
});
