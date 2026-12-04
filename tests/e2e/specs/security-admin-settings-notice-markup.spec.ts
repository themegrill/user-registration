import { test } from "@playwright/test";
import { runSecurityRegression, withWordPressCore } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Strip class and data attributes from settings notices (isolated PHP) @fresh @security", async () => {
  test.setTimeout(120_000);
  await withWordPressCore((core) => runSecurityRegression("admin-settings-notice-markup", 5, core));
});
