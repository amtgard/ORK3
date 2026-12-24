# Email

## What sends mail

| Message | Type | Where | How |
|---|---|---|---|
| Password reset | `password_reset`, essential | `Authorization::ResetPassword` | directly |
| Sign-in link code | `sign_in_code`, essential | `IdpIntegration::sendClaimMail` | directly |
| Welcome, for a new player | `welcome`, essential | `PlayerEmails::Registered`, from `Model_Player` | queue |
| We missed you, for a new player | `missed_you`, optional | `PlayerEmails::Run`, from `bin/queue-player-emails.php` | queue |
| Custom emails from the Email Designer | `custom_...`, optional | either of those two | queue |
| Your recommendation was granted | `rec_granted`, optional | `Notification::notifyRecommendationGranted` | queue |
| A recommendation you seconded was granted | `second_granted`, optional | the same | queue |

## Essential and optional

Every type is listed in `EmailPreference::TYPES` or comes from the Email Designer, and the queue refuses one that is in neither.

- **Essential** mail (password resets, sign-in codes, the welcome) is always sent. It ignores preferences, has no unsubscribe link, and says so at the foot of the message.
- **Optional** mail starts on. Players can turn off each type, or all of it, in Email Preferences on their own profile or from the unsubscribe link. "All" also covers types added later. Only the player can change this.

To add an optional email in code, add its type to `TYPES` and call `MailQueue::Add`. The switch in Email Preferences, the footer and the unsubscribe link follow from that. Never mark a type essential to get around preferences.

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

## The Email Designer

ORK admins write the emails for new players at **Admin > Email Designer** (`EmailDesigner`), including the two that come with the ORK. A design is a subject, a preview line and a list of blocks: banner, text, park schedule, numbered steps, park officers, button, image and closing line.

- **Tags** such as `{{persona}}` are filled in for each player. The editor's Add tag menu lists them all, with an example of each. When the ORK has nothing for a tag it uses a stand-in ("your Monarch"). To add a tag, add it to `EmailRender::TAGS` or `LINKS`, and to `values()`.
- **Show this** limits a block or a step to some players: registered by themselves or by an officer, waiver on file or not, park day coming up or not.
- **Text** takes `**bold**` and `[a link](https://...)`. HTML is shown as typed, never run.
- **Drafts** are not sent. Publishing replaces what is sent from then on, and is refused while there is an unknown tag, a bad link or an empty block. Publishing and stopping are in the audit log, with both versions.
- **The footer** is added by the ORK and cannot be edited.

A custom email is sent either when a player registers or after a number of days without a park sign-in, and always to new players only. It cannot be sent to a list or on demand; see "Before sending announcements". It is always optional: once published, players see its name in Email Preferences and can turn it off. When it has been sent is fixed once published, so the reason in the footer stays true. After that it can be stopped but not deleted, so old unsubscribe links go on working.

| Part | Where |
|---|---|
| Storing, checking and publishing | `EmailDesign`, table `ork_email_design` |
| The welcome and "we missed you" as they come | `EmailDesignDefaults`. They have a row only once edited |
| Filling in a design | `EmailRender`, `orkui/template/revised-frontend/email/design.tpl` |
| The player's park, schedule and officers, and the sample player | `ParkEmail` |
| Who gets what, and when | `PlayerEmails` |

If a stored design cannot be read, a built-in email goes out as it came, and a custom one is not sent.

## Who gets them

Only players who registered on the site, by themselves or through an officer, since this was released (`ork_new_player_email`). Players from the public API or an import do not. Each player gets each email once ever, recorded in `ork_email_once`, which is never cleared.

**The welcome** counts as essential because it confirms the account and is only ever sent once, so keep it to getting started. Most new players register at the park on their first visit, so it is written to bring them back, not to recruit them. Its rules come from amtgard.com's Learn the Basics; check them when a new rulebook comes out.

**"We missed you"**, and custom emails for players who stop signing in, go out when the last park sign-in (or registration, if they never signed in) was that many days ago.

- Long-time players are never sent one, so the first run is not a mass mailing to old addresses.
- They are skipped while nobody has signed in at the player's park for three weeks: the park is on a break, or its sign-ins have not been entered.
- They are not sent more than 6 days late, so a cron outage does not cause a late batch. A player who is missed this way, or has it turned off, can still get it the next time they lapse.

Dates in the schedule start from the day after the email is written.

## Add to calendar

Each park day in the schedule block links to Google Calendar and to `ParkDay/ics/<parkday id>`, a calendar file for Apple Calendar and Outlook (`ParkDayCalendar`). The event repeats the way the park day does. It is a copy, not a subscription, so it does not follow later schedule changes; its notes say so and link to the park page. The ORK has no end times, so three hours is assumed.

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

1. Apply `db-migrations/2026-12-24-mail-queue.sql`, `2026-12-24-email-preferences.sql`, `2026-12-24-new-player-email.sql` and `2026-12-24-email-design.sql`, then restart PHP.
2. Run `php bin/send-test-mail.php` to an address you can read.
3. Add the cron line from the top of `bin/send-mail-queue.php`. Without it neither the welcome nor any optional email goes out.
4. Add the daily cron line from the top of `bin/queue-player-emails.php`. It needs `HTTP_HOST`, because the links in the email are built from it.
5. Let `POST` requests to `Route=Unsubscribe/` through Cloudflare's bot checks, or the Unsubscribe button in Gmail and other mail apps fails. The link in the message works without this.

## PHPMailer

It is committed in `system/lib/vendor/PHPMailer/`, not installed with Composer: the production image has no Composer and `vendor/` is not in git. To update it, replace the three class files, `LICENSE` and `VERSION` from the [release](https://github.com/PHPMailer/PHPMailer/releases), change the version in `NOTICE`, stage them with `git add -f` (`.gitignore` hides every folder named `vendor`), and run the mail tests. Production is PHP 8.1. Watch the project's security advisories, since nothing updates it for us.
