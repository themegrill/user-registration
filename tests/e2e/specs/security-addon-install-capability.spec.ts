import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Require install and activate capabilities for addon installation helper (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("addon-install-capability", 17);
});
