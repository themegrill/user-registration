import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

test("REST addon deactivation respects multisite plugin permissions (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("rest-module-deactivation", 30);
});
