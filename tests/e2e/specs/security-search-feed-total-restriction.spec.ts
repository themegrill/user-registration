import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Leave restricted posts out of search and feed totals (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("search-feed-total-restriction", 10);
});
