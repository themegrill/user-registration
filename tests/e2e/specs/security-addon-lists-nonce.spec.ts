import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Require a nonce before fetching membership add-on lists (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("addon-lists-nonce", 14);
});
