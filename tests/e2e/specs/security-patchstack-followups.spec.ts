import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Gate form previews, guard the upgrade price and escape notice shortcodes (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("patchstack-followups", 28);
});
