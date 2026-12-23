import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Bulk member delete goes through wp_delete_user (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("members-bulk-delete", 10);
});
