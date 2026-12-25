import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Whole Site rule restricts the WooCommerce shop page once (isolated PHP) @fresh @content-restriction", async () => {
  await runSecurityRegression("whole-site-shop-restriction", 20);
});
