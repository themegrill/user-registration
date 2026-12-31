import { test } from "@playwright/test";
import { runSecurityRegression, withWordPressCore } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Keep restricted text out of the paywall preview (isolated PHP) @fresh @security @content-restriction", async () => {
  test.setTimeout(120_000);
  await withWordPressCore((core) => runSecurityRegression("paywall-preview", 69, core));
});
