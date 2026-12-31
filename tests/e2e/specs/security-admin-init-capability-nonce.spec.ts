import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Require capability and nonce on admin_init setup wizard and install notice handlers (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("admin-init-capability-nonce", 11);
});
