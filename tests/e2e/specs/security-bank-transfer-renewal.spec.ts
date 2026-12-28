import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Extend the subscription when approving a Bank Transfer renewal (isolated PHP) @fresh @membership", async () => {
	await runSecurityRegression("bank-transfer-renewal", 28);
});
