import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

test("a replayed resend link does not reset a confirmed user @fresh @security", async () => {
  await runSecurityRegression("email-resend-confirmed-user", 10);
});
