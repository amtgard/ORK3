# Email

## What sends mail

| Message | Where | How |
|---|---|---|
| Password reset | `Authorization::ResetPassword` | directly |
| Sign-in link code | `IdpIntegration::sendClaimMail` | directly |

Nothing uses the queue yet.

## Sending

**Someone is waiting for it, or it holds a secret:** send directly.

```php
$mail = new Mail();
if (!$mail->send($email, 'Subject', '<p>HTML body</p>')) {
    error_log('...: ' . $mail->error());   // tell the player too
}
$mail->close();
```

**Anything else:** queue it. The page does not wait, and failures are retried.

```php
Ork3::$Lib->mailqueue->Add($mundaneId, 'rec_granted', 'Subject', '<p>HTML body</p>', '', 'rec_granted:' . $recId);
```

- The last argument is an optional key. A second message with the same key is ignored.
- Escape anything a player typed with `htmlspecialchars()` before putting it in the HTML.
- **Never queue a password or a code.** Queued bodies are stored in plain text for 90 days.
- Players who are suspended, banned, In Memoriam or have no valid address are skipped, both when queuing and when sending.

`bin/send-mail-queue.php` sends the queue, about 5 messages a second and up to 250 a run. A message that is turned away for now is tried 4 times over about 2.5 hours. If the mail server is unreachable, refuses our login or says we are over our limit, the run stops and nobody's attempts are used up.

## Before sending anything players did not ask for

These do not exist yet, and notification or announcement email needs them:

- a setting where players choose what they receive, and an unsubscribe link (`Mail::send` accepts a `List-Unsubscribe` header; the queue does not carry headers yet);
- bounce and complaint handling from SES, so we stop mailing dead addresses. Too many bounces can get the account paused, which would also stop password resets.

## Settings

Constants in `config.php`, or environment variables of the same name in dev:

| Setting | If empty |
|---|---|
| `AMAZON_SES_HOST`, `AMAZON_SES_USERNAME`, `AMAZON_SES_PASSWORD` | no mail is sent |
| `AMAZON_SES_FROM_EMAIL` | `ork3@amtgard.com` |
| `AMAZON_SES_PORT` | `587` |
| `AMAZON_SES_ENCRYPTION` | TLS is required. `none` is for Mailpit only |

## Local development

With `.dev.env` copied from `.dev.env.example`, all mail goes to Mailpit and none is delivered. Read it at http://localhost:19025.

If you already had a `.dev.env`, copy the mail lines from the example into it. Then rebuild, because the settings are passed on by a script inside the image:

```
docker-compose -f docker-compose.php8.yml up -d --build
docker exec ork3-php8-app env ENVIRONMENT=DEV php /var/www/ork.amtgard.com/bin/send-test-mail.php you@example.com
```

## Deploying

1. Apply `db-migrations/2026-12-24-mail-queue.sql`, then restart PHP.
2. Run `php bin/send-test-mail.php` to an address you can read.
3. Add the cron line from the top of `bin/send-mail-queue.php` once something uses the queue.

## PHPMailer

It is committed in `system/lib/vendor/PHPMailer/`, not installed with Composer: the production image has no Composer and `vendor/` is not in git. To update it, replace the three class files, `LICENSE` and `VERSION` from the [release](https://github.com/PHPMailer/PHPMailer/releases), change the version in `NOTICE`, stage them with `git add -f` (`.gitignore` hides every folder named `vendor`), and run the mail tests. Production is PHP 8.1. Watch the project's security advisories, since nothing updates it for us.
