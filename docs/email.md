# Email

## What sends mail

| Message | Type | Where | How |
|---|---|---|---|
| Password reset | `password_reset`, essential | `Authorization::ResetPassword` | directly |
| Sign-in link code | `sign_in_code`, essential | `IdpIntegration::sendClaimMail` | directly |
| Welcome, for a new player | `welcome`, essential | `WelcomeEmail::Queue`, from `Model_Player` | queue |
| We missed you, for a new player | `missed_you`, optional | `MissedYouEmail::Run`, from `bin/queue-missed-you.php` | queue |
| Your recommendation was granted | `rec_granted`, optional | `Notification::notifyRecommendationGranted` | queue |
| A recommendation you seconded was granted | `second_granted`, optional | the same | queue |

## Essential and optional

Every type is listed in `EmailPreference::TYPES`, and the queue refuses one that is not.

- **Essential** mail (password resets, sign-in codes, the welcome) is always sent. It ignores preferences, has no unsubscribe link, and says so at the foot of the message.
- **Optional** mail starts on. Players can turn off each type, or all of it, in Email Preferences on their own profile or from the unsubscribe link. "All" also covers types added later. Only the player can change this.

To add an optional email, add its type to `TYPES` and call `MailQueue::Add`. The switch in Email Preferences, the footer and the unsubscribe link follow from that. Never mark a type essential to get around preferences.

`ork_email_optout` holds only what was turned off, so no row means on. If the table cannot be read, optional mail is not sent.

The unsubscribe page (`Unsubscribe/index/<token>/<type>`) needs no sign-in, and its link can only turn email off. Opening it changes nothing, because mail scanners open links; it takes the button, or the one-click request a mail app sends.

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
- The footer and unsubscribe link are added for you.
- **Never queue a password or a code.** Queued bodies are stored in plain text for 90 days.
- A message that has waited 3 days is dropped, so turning cron back on does not send old news.
- Players who are suspended, banned, In Memoriam or have no valid address are skipped, both when queuing and when sending.

`bin/send-mail-queue.php` sends the queue, about 5 messages a second and up to 250 a run. A message that is turned away for now is tried 4 times over about 2.5 hours. If the mail server is unreachable, refuses our login or says we are over our limit, the run stops and nobody's attempts are used up.

## Before sending announcements

Bounce and complaint handling from SES does not exist yet, and larger mailings need it, so we stop mailing dead addresses. Too many bounces can get the account paused, which would also stop password resets.

## Registering

Every page that creates a player presents the email address as required. Leaving it blank shows a warning, and only declining a second time goes ahead (`EmailDeclined`, checked by `Player::RegistrationEmailError`). `Player.CreatePlayer` in the public API does not check this, so older apps keep working.

Self-registration copies the email into the username. Usernames were visible to anyone through the API and player search, so one containing `@` is now shown only to people who may see the account, and only ORK admins can search by it (`Player::PublicUsername`).

## The welcome email

Sent once to a new player with an email address, whether they registered themselves or an officer added them on the site. Players created through the public API or an import do not get it. It counts as essential because it confirms the account and is only ever sent once.

Most new players register at the park on their first visit, so it is written to bring them back, not to recruit them. Dates start from the day after they register.

The park's schedule, address, directions, website, heraldry and officers are read when the player registers, and anything the park has not filled in is left out. The wording is in `orkui/template/revised-frontend/email/welcome.tpl` and `WelcomeEmail` (`Steps`, `Rules`, and `text` for the plain-text version). The parts it shares with the next email are in `ParkEmail` and the `_*.tpl` files beside it. The rules come from amtgard.com's Learn the Basics, so check them when a new rulebook comes out.

## The "we missed you" email

Sent when a new player's last park sign-in (or registration, if they never signed in) was three weeks ago. Each player gets it once ever, recorded in `ork_new_player_email`, which is never cleared.

- Only players who registered on the site since this was released are watched. Long-time players are never sent it, so the first run is not a mass mailing to old addresses.
- It is skipped while nobody has signed in at the player's park for three weeks: the park is on a break, or its sign-ins have not been entered.
- It is not sent more than 27 days after the last sign-in, so a cron outage does not cause a late batch. A player who is missed this way, or has it turned off, can still get it the next time they lapse.

## Add to calendar

Each park day in both emails links to Google Calendar and to `ParkDay/ics/<parkday id>`, a calendar file for Apple Calendar and Outlook (`ParkDayCalendar`). The event repeats the way the park day does. It is a copy, not a subscription, so it does not follow later schedule changes; its notes say so and link to the park page. The ORK has no end times, so three hours is assumed.

A full HTML page like these puts `MailQueue::FOOTER` where the footer goes.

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

1. Apply `db-migrations/2026-12-24-mail-queue.sql`, `2026-12-24-email-preferences.sql` and `2026-12-24-new-player-email.sql`, then restart PHP.
2. Run `php bin/send-test-mail.php` to an address you can read.
3. Add the cron line from the top of `bin/send-mail-queue.php`. Without it neither the welcome nor any optional email goes out.
4. Add the daily cron line from the top of `bin/queue-missed-you.php`. It needs `HTTP_HOST`, because the links in the email are built from it.
5. Let `POST` requests to `Route=Unsubscribe/` through Cloudflare's bot checks, or the Unsubscribe button in Gmail and other mail apps fails. The link in the message works without this.

## PHPMailer

It is committed in `system/lib/vendor/PHPMailer/`, not installed with Composer: the production image has no Composer and `vendor/` is not in git. To update it, replace the three class files, `LICENSE` and `VERSION` from the [release](https://github.com/PHPMailer/PHPMailer/releases), change the version in `NOTICE`, stage them with `git add -f` (`.gitignore` hides every folder named `vendor`), and run the mail tests. Production is PHP 8.1. Watch the project's security advisories, since nothing updates it for us.
