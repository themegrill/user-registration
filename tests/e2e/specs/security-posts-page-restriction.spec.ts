import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Restrict the Posts page with a page access rule (isolated PHP) @fresh @content-restriction", async () => {
  await runSecurityRegression("posts-page-restriction", 8);
});
