# Email

## What sends mail

| Message | Type | Where | How |
|---|---|---|---|
| Password reset | `password_reset`, essential | `Authorization::ResetPassword` | directly |
| Sign-in link code | `sign_in_code`, essential | `IdpIntegration::sendClaimMail` | directly |
| Welcome, for a new player | `welcome`, essential | `PlayerEmails::Registered`, from `Model_Player` | queue |
| We missed you, for a new player | `missed_you`, optional | `PlayerEmails::Run`, from `bin/queue-player-emails.php` | queue |
| Custom emails from the Email Designer | `custom_...`, optional | one of those two | queue |
| Newsletters and announcements | `newsletter`, `announcement`, optional | `EmailMailing`, from `bin/send-mail-queue.php` | queue |
| Your recommendation was granted | `rec_granted`, optional | `Notification::notifyRecommendationGranted` | queue |
| A recommendation you seconded was granted | `second_granted`, optional | the same | queue |

## The Email Console

ORK admins manage all of it at **Admin > Email Console** (`EmailConsole`):

- **Email Status:** whether the mail server is set up, when the two cron jobs last ran, what is waiting, how the last password reset and verification code went, and whether bounce reports arrive.
- **Emails:** a switch for each one, and one for all of them except password resets and verification codes.
- **Look up a player:** what they were sent in the last 90 days, and why they would not get something.
- **Newsletters and announcements** of every design, **delivery** numbers, and what **could not be sent**.

### Switches

`EmailSwitch` keeps them in `ork_email_switch`. For the ORK no row means on; for a kingdom it means off. The queue asks again just before sending, so copies already waiting are dropped, and a newsletter going out stops partway. Changes are in the audit log. Publishing an email in the designer turns it on.

- With password resets off, the forgot-password page says to ask an officer, whoever asks. With verification codes off, `BeginClaimOrkMail` answers with an error.
- If the switches cannot be read, only essential mail is sent.

**Kingdoms:** every email starts **off** for every kingdom, except password resets and verification codes, which a kingdom cannot turn off. Players get the rest, the welcome included, only once their home kingdom turns it on. Players in no kingdom get what the ORK has on. Those who can manage a kingdom (the same people as for Roles & Permissions) choose in **Email Settings**, on the Admin Tasks tab of the kingdom's page (`EmailSettings/kingdom/<id>`). A principality chooses for itself. A kingdom cannot turn on what the ORK has turned off.

A red dot on the Admin Tasks tab, the Email Settings link and each email leads managers there until each email has been turned on or left off on purpose. A new email published in the designer starts off and brings the dot back. What was not sent while an email was off is not sent later, except that emails some days after registering or lapsing still go out if they are no more than 6 days late. Email Preferences tells players what their kingdom has not turned on, and the Email Console lists what each kingdom has on.

`EmailStatus` works out what the console shows. The jobs and the direct senders call `EmailStatus::Note`, which keeps the last success and failure of each in `ork_email_job`.

## Essential and optional

Every type is listed in `EmailPreference::TYPES` or comes from the Email Designer, and the queue refuses one that is in neither.

- **Essential** mail (password resets, sign-in codes, the welcome) ignores preferences, has no unsubscribe link, and says so at the foot of the message.
- **Optional** mail starts on for each player, once their kingdom has turned it on. Players can turn off each type, or all of it, in Email Preferences on their own profile or from the unsubscribe link. "All" also covers types added later. Only the player can change this.

To add an email, see "Adding a kind of email". Never mark a type essential to get around preferences.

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
- **Never queue a password or a code.** Queued bodies are stored in plain text for 90 days (a newsletter's only until it is sent).
- A message that has waited 3 days is dropped, so turning cron back on does not send old news.
- Players who are suspended, banned, In Memoriam or have no valid address are skipped, both when queuing and when sending.

`bin/send-mail-queue.php` sends the queue, about 5 messages a second and up to 250 a run. A message that is turned away for now is tried 4 times over about 2.5 hours. If the mail server is unreachable, refuses our login or sender address, or says we are over our limit or paused, the run stops and nobody's attempts are used up.

## Bounces and complaints

Amazon SES tells us when an address does not exist or someone marks a message as spam, and we stop mailing it (`EmailFeedback`). SES publishes to an SNS topic, and SNS posts to `Route=MailFeedback/ses`. A report counts only if AWS signed it and it came from our own topic.

| Reported | Queued optional mail | Queued essential mail (the welcome) | Password resets, sign-in codes |
|---|---|---|---|
| Permanent bounce | stops | stops | still tried |
| Marked as spam | stops | sent | sent |
| Temporary bounce, e.g. a full mailbox | sent | sent | sent |

- It is about the address, not the player: people who share one share the result, and changing the address starts clean. `ork_email_suppression` keeps a hash of it.
- Resets and codes are still tried because someone asked for them, and they are the way back in if the report was wrong.
- A player whose address bounces gets a notice on their profile. In Email Preferences they can ask us to try again; another bounce stops it again. Officers who can reset the account see that the address bounces.
- The Email Console shows the last 30 days, and says when reports are not set up or have never arrived.
- If the table cannot be read, optional mail is not sent.

### Setting it up
In the AWS region the ORK sends from:

1. Create a standard SNS topic, and put its ARN in `AMAZON_SES_FEEDBACK_TOPIC` in `config.php`. Do this before step 2.
2. Add a subscription to the topic: HTTPS, `https://<ork address>/orkui/index.php?Route=MailFeedback/ses`, with raw message delivery **off** (raw messages are not signed). The ORK confirms it by itself; the console should say "Confirmed" within a minute. If not, look for "Email feedback" in the PHP log, and check that Cloudflare lets the `POST` through.
3. In SES, open the identity the ORK sends from, and under Notifications set the topic for both bounces and complaints. If one is already set there, something else uses it: add the subscription to that topic instead, and use its ARN in step 1.
4. Test: `php bin/send-test-mail.php bounce@simulator.amazonses.com`, and the same with `complaint@`. These addresses are Amazon's and do not count against us. Both should show in the Email Console within a minute or two.

The web server needs to reach `sns.<region>.amazonaws.com` over HTTPS. If other sites send from the same SES identity, such as Amtgard Sign-In, their bounces and complaints count here too.

SES can also keep a list of its own (Suppression list, in its console). Leave it on. If a player's address works again but still bounces, remove it from there as well.

## Newsletters and announcements

Write one in the Email Designer, then **Choose who gets it** (`EmailDesigner/send/<type>`, ORK admins only). The page counts as you choose, says who is left out and why, and asks before sending.

**Who can be chosen:** all of Amtgard, or any mix of kingdoms and parks; every player, or current park or kingdom officers (by where they hold office); and when they last signed in at a park. "Not in the last 6 months" finds people to win back. Leaving the places empty means nobody, never everybody.

**Who is always left out:** players who are suspended, banned, inactive or In Memoriam, and addresses that bounce or marked us as spam. Each address gets one copy, however many players share it, and none if any of them turned this kind off.

**Turning it off:** every newsletter shares one entry in Email Preferences, and every announcement another. If each had its own, unsubscribing would not stop the next one.

**Sending:** `EmailMailing::Start` saves a copy of the design and the rules. `bin/send-mail-queue.php` then queues and sends it in batches, after any other mail, at roughly 7,500 an hour. It can be stopped partway. It stops by itself when

- 10 or more addresses, and over 5%, have bounced since it started,
- 5 or more people, and over 0.2%, have marked email as spam, or
- nothing could be sent for 3 days.

**Sending wider later:** the same email can be sent again to more people, and anyone who got it in the last 90 days is skipped unless you say otherwise. That is also how to carry on after a stop, unless it was a repeat to people who already had it: then tick the box again, and everyone chosen gets it once more. A copy that was skipped or refused does not count.

The footer carries Amtgard's registered address, which US law (CAN-SPAM) requires in promotional email. If it moves, change `EmailMailing::POSTAL_ADDRESS`.

### Before the first one
1. Set up bounce reports. Nothing can be sent without them.
2. Check in the SES console that the daily sending limit covers the mailing **and** everyday mail. Once the limit is reached, password resets fail too.
3. Send yourself a test from the editor, then send to your own park first. Check that the Unsubscribe link in the message starts with `https://`: Gmail and Yahoo require a working one-click unsubscribe from large senders, and the ORK offers it only over https. If it says `http://`, fix `HTTP_UI_REMOTE` in `config.php`.
4. Then widen it in steps, most recent players first. The oldest addresses bounce the most.

## Registering

Every page that creates a player presents the email address as required. Leaving it blank shows a warning, and only declining a second time goes ahead (`EmailDeclined`, checked by `Player::RegistrationEmailError`). `Player.CreatePlayer` in the public API does not check this, so older apps keep working.

Self-registration copies the email into the username. Usernames were visible to anyone through the API and player search, so one containing `@` is now shown only to people who may see the account, and only ORK admins can search by it (`Player::PublicUsername`).

## The Email Designer

ORK admins write the ORK's emails in the Email Designer (`EmailDesigner`, linked from the Email Console): every one in the table at the top, and their own. A design is a subject, a preview line, colors and a list of blocks. New ones start from a layout (simple, newsletter, announcement) or a copy.

- **Blocks:** banner, text, big text, button (one or two), image, columns, numbered steps, list from the ORK, park schedule, park officers, divider, closing line. Any block can start a new section with its own background.
- **Tags** such as `{{persona}}` are filled in for each player. The Add tag menu lists what the email can use. When the ORK has nothing for a tag it uses a stand-in ("your Monarch"), or your own: `{{monarch|the Monarch}}`.
- **List from the ORK** repeats its text for each park day, officer or upcoming kingdom event, with `{{item.name}}` and the like for the entry's details. A line whose details are missing is left out.
- **Show this** limits a block, step or column to some players: by how they registered, their waiver, or any tag having a value, being empty, or being (or not being) something. All of a block's conditions must hold.
- **Text** takes `**bold**`, `*italic*`, `[a link](https://...)`, `## ` headings, and `- ` or `1. ` lists. HTML is shown as typed, never run, because there is nothing in the ORK that could make it safe.
- **Images** are uploaded (shrunk to 1200 pixels wide and stored in `assets/email/`) or linked from an `https://` address. Uploads are kept, since sent emails go on showing them.
- **Drafts** are not sent. Publishing replaces what is sent from then on, and is refused while there is an unknown tag, a bad link or an empty block. Publishing is in the audit log, with both versions.
- **Send a test** emails what is on the page, saved or not, to up to 10 addresses. Each gets its own copy, marked [Test] in the subject, at once and whatever the switches say. Addresses that bounce or marked us as spam are left out. The audit log keeps who sent it and how many, not the addresses.
- **The footer** is added by the ORK and cannot be edited.

Password resets and sign-in codes can't be published without the password or code. If a design fails anyway, `PlayerEmails::Account` sends the original, and failing that the bare details.

A custom email goes to new players: when they register, a number of days after that, or a number of days after their last park sign-in. It is always optional: once published, players see its name in Email Preferences and can turn it off. When it is sent is fixed once published, so the reason in the footer stays true. After that it can be turned off but not deleted, so old unsubscribe links go on working.

**Newsletters and announcements** are not published but sent, to players you choose: see "Newsletters and announcements".

| Part | Where |
|---|---|
| What an email can be about, and its own tags and lists | `EmailMoment` |
| Storing, checking and publishing | `EmailDesign`, table `ork_email_design` |
| The ORK's own emails as they come, and the layouts | `EmailDesignDefaults`. An email has a row only once edited |
| Filling in a design | `EmailRender`, `orkui/template/revised-frontend/email/design.tpl` |
| The player's park, schedule, officers and events, and the sample player | `ParkEmail` |
| Who gets what, and when | `PlayerEmails` |
| Newsletters and announcements | `EmailMailing`, table `ork_email_mailing` |

If a stored design cannot be read, one of the ORK's own goes out as it came, and a custom one is not sent.

### Adding a kind of email
For example "your dues run out soon". The designer itself does not change.

1. Add an entry to `EmailMoment::ALL`: when it is sent, who gets it, and its tags, links and lists, each with a sample for previews.
2. Add the ORK's version to `EmailDesignDefaults::All`, and its name, detail and reason to `EmailPreference::TYPES` under the same key.
3. Where it happens, call `Ork3::$Lib->playeremails->Notify('dues_soon', $mundaneId, ['paid_until' => 'March 1'], $key)`. `$key` names the event, so it is told once.

Set `custom` in the entry to let admins write their own emails for it, too; these need no step 2. To add a tag for every email, add it to `EmailRender::TAGS` or `LINKS`, and to `values()`; if it comes from the park's days, officers or events, add it to `UsesPark()` too.

## Who gets the new-player emails

The welcome, "we missed you" and custom emails go only to players who registered on the site, by themselves or through an officer, since this was released (`ork_new_player_email`). Players from the public API or an import do not. Each player gets each email once ever, recorded in `ork_email_once`. That is kept for good, unless the queue skipped the message without sending it.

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
| `AMAZON_SES_FEEDBACK_TOPIC` (with the real SES, anything but an ARN counts as empty) | bounces and complaints are not received, and newsletters and announcements can't be sent |

## Local development

With `.dev.env` copied from `.dev.env.example`, all mail goes to Mailpit and none is delivered. Read it at http://localhost:19025.

If you already had a `.dev.env`, copy the mail lines from the example into it. Then rebuild, because the settings are passed on by a script inside the image:

```
docker-compose -f docker-compose.php8.yml up -d --build
docker exec ork3-php8-app env ENVIRONMENT=DEV php /var/www/ork.amtgard.com/bin/send-test-mail.php you@example.com
```

## Deploying

1. Apply `db-migrations/2026-12-24-mail-queue.sql`, `2026-12-24-email-preferences.sql`, `2026-12-24-new-player-email.sql`, `2026-12-24-email-design.sql`, `2026-12-24-email-suppression.sql`, `2026-12-24-email-mailing.sql` and `2026-12-24-email-console.sql`, then restart PHP.
2. Run `php bin/send-test-mail.php` to an address you can read.
3. Add the cron line from the top of `bin/send-mail-queue.php`. Without it neither the welcome nor any optional email goes out. It needs `HTTP_HOST`, because the links in newsletters are built from it.
4. Add the daily cron line from the top of `bin/queue-player-emails.php`. It needs `HTTP_HOST` too.
5. Make sure PHP can write to `assets/email/`, for images uploaded in the Email Designer.
6. Let `POST` requests to `Route=Unsubscribe/` through Cloudflare's bot checks, or the Unsubscribe button in Gmail and other mail apps fails. The link in the message works without this.
7. Set up bounce reports: see "Bounces and complaints". `Route=MailFeedback/` needs the same Cloudflare exception.
8. Open **Admin > Email Console** and check that nothing needs attention.

## PHPMailer

It is committed in `system/lib/vendor/PHPMailer/`, not installed with Composer: the production image has no Composer and `vendor/` is not in git. To update it, replace the three class files, `LICENSE` and `VERSION` from the [release](https://github.com/PHPMailer/PHPMailer/releases), change the version in `NOTICE`, stage them with `git add -f` (`.gitignore` hides every folder named `vendor`), and run the mail tests. Production is PHP 8.1. Watch the project's security advisories, since nothing updates it for us.
