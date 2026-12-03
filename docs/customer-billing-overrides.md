# Customer VM creation fee overrides

Global defaults remain under `/settings/billing`. Admins with customer read and billing management permissions can override the creation fee from a customer's **اطلاعات و تنظیمات** tab.

Each field inherits independently. A missing settings row or a null field uses the current global value. Explicit `false` disables the fee; an explicit `0` percentage makes creation free. Clear the percentage and select the global status option to restore inheritance.

The workspace owner's settings apply to both portal and API creation, including actions by workspace members. The existing minimum wallet balance remains the greater of half the monthly price and the effective creation fee. A free creation fee does not waive the minimum wallet balance or recurring VM charges. Rebuild fees use the effective creation fee multiplied by the existing workspace rebuild multiplier.

The resolver returns an immutable pricing snapshot for consistent balance checks and charges within a creation request. Transaction metadata records the effective percentage and each setting's source. Admin changes record before/after overrides in the existing audit log. Existing invoices and transactions are not recalculated.

## Deployment and compatibility

Run the additive `create_customer_billing_settings_table` migration before publishing the new application code. No customer backfill is needed. Existing global `AppSetting` accessors and API response fields remain available. Production's normal Deployer process runs migrations before switching releases and restarts workers afterward.

Old code can ignore the additional table. If application code is rolled back after overrides have been configured, old code resumes global fee calculations. Preserve the table and account for that billing behavior before rollback; do not drop customer overrides as part of a routine code rollback.
