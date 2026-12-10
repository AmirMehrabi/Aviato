# Notifications and email templates

## Production setup

Deploy the code, run `php artisan migrate --force`, rebuild frontend assets, and restart queue workers (`php artisan queue:restart`, or `php artisan horizon:terminate` when using Horizon). The normal production deployment handles these steps. Keep the existing application key: stored SMTP credentials and queued notification jobs use it for encryption.

1. Open **Admin → Settings → Email**. Save the SMTP connection and sender identity, then send a test email.
2. Open **Admin → Settings → Templates and notifications** (`/settings/notifications`). Check the public logo URL, website address, and tagline. The default logo is Aviato's existing color PNG, served from `APP_URL`.
3. Expand an event to edit its subject and plain-text message, enable its channels, preview the saved email, or send a sample. Samples use demonstration values; `123456` in a sample is never a valid security code. Save before previewing or testing. Restore returns both the text and channel settings to the suggested defaults.
4. New optional email events start disabled. Enable the desired events individually. Ticket emails additionally require the existing **Ticket settings → Email notifications** switch. Security code emails are mandatory.
5. Customers can open **Profile → Notification settings** (`/profile/notifications`) to choose email and in-app delivery for optional customer events. These preferences apply across their workspaces. Admins must also enable the selected channel globally.

Available events: password recovery code, login code, email verification code, successful sign-in, password changed through recovery, workspace invitation, workspace wallet balance, VM retention/shutdown/deletion warning, server ready, payment received, node transfer completion (admin), and the existing ticket events for customers/support staff. The template page also manages the VM creation and wallet top-up SMS settings and the admin VM deletion inbox notification.

Subjects and messages support the listed `{{variable}}` placeholders. User content is escaped in the shared branded email layout; saved templates are never executed as Blade or HTML. Authentication codes are inserted separately, so editing a message cannot accidentally remove the code. Each event shows its suggested copy as a reference. `{{body}}` preserves event-specific information such as retention deadlines and ticket details.

## Delivery behavior

All customer emails use persistent background queues and saved SMTP settings. Authentication emails use the dedicated `auth-mail` queue; optional emails use `mail`. Authentication jobs encrypt codes in queue storage, retry up to three attempts, and skip expired, replaced, or consumed codes. Optional event emails queue after commit, retry three times with increasing delays, and recheck recipient preferences and global event settings before delivery. Keep Horizon running with both dedicated email supervisors. `MAIL_QUEUE_CONNECTION` defaults to `redis`; synchronous and non-persistent queue drivers are rejected so SMTP cannot block customer requests. SMTP has an eight-second socket timeout and email jobs have a thirty-second worker timeout. Templates and SMTP changes are picked up without waiting for the worker to restart; restart workers after deploying code changes.

The admin template page shows queued, server-accepted, failed, and suppressed optional email deliveries, plus attempt counts. Server acceptance does not confirm inbox delivery. Authentication email delivery states are included; codes are never included. Sample emails are excluded from the history. Delivery records contain event, recipient, state, and timestamps, without codes, passwords, or raw transport errors. Confirmation messages say the email is queued, not delivered. Missing SMTP settings fail in the worker rather than falling back to a logging mailer. The usual SMTP retry ambiguity applies: a connection failure after server acceptance can cause a duplicate email.

## Test customer password recovery in production

1. Configure SMTP and send the connection test.
2. Sign out of the customer portal, open **Forgot password**, and enter the email address of your customer account (entering a phone number chooses SMS).
3. Open the branded recovery email and enter its six-digit code within ten minutes.
4. Choose a new password and sign in with it. The code is single use. A replacement code invalidates a previously verified recovery session.

Local automated tests cover the complete recovery flow using the generated code, code expiry after verification, replacement and reuse rejection, branded template rendering, editing/restoring, channel preferences, and queued delivery. No live customer email is sent by these tests.

## Initial server credentials

When server-ready email is enabled, newly provisioned servers include name, IP address, username, and the initial password in a dedicated email section. This section and the instruction to change the password on first login remain present even with custom message copy. Server name, IP, and username are also available as `{{server_name}}`, `{{server_ip}}`, and `{{username}}` placeholders. Passwords are deliberately not template placeholders or in-app notification data.

The initial password travels through encrypted provisioning and email queue payloads; it is not saved back to the VM record, notification inbox, or delivery history. This works for servers created after deployment. Already-hashed passwords cannot be recovered for older servers or manually requeued provisioning jobs. If no password is available, the email explains how to use the configured SSH key or check/reset credentials in the panel. The email requests a password change; it does not force an operating-system password change.

## Admin VM and wallet notifications

The VM creation email and inbox events confirm registration. The customer SMS still uses `aviato-vm-created-customer` with the machine ID in `%token`. The admin SMS waits for successful initial provisioning with a saved IP. Active admins with VM read access and a mobile number receive it.

| Kavenegar template | `%token` | `%token20` | `%token10` |
| --- | --- | --- | --- |
| `aviato-vm-created-admin-v2` | Machine ID | Creator name | VM IP address |
| `aviato-wallet-topup-admin` | Payment ID | Payer name | Credited amount and currency |

The wallet SMS goes to active admins with billing read access and a mobile number after the gateway payment credits the wallet. It starts disabled. SMS delivery uses the persistent `mail` queue and rechecks permissions, gateway, and settings before sending.

The VM deletion event creates an admin inbox entry when a person's delete request completes. It includes the requester's name and the deletion result, and links to the read-only VM details page.

### SMS cutover

1. Submit missing templates with `php artisan notifications:configure-admin-sms --apply`. Use `--sender` to select the approved Kavenegar line. Run the command without `--apply` to check approval status and confirm the provider's text matches the app's suggested copy.
2. With a staging recipient, verify names containing spaces, an IPv4 address with dots, an IPv6 address with colons, and a wallet amount with its currency.
3. Drain legacy VM creation SMS jobs before deploying. Run the migrations and restart queue workers as part of deployment.
4. Open **Admin → Settings → Templates and notifications** and enable the approved wallet SMS. The admin VM creation SMS carries forward its existing enable switch and uses the new template name.
