# ORK app for Zapier: design

Status: **draft for review. Nothing is built.** Builds on PR #631 (connected channels), which builds on PR #628.
Both were open and unmerged on 2026-12-27.

## What changes for a kingdom or park

Today an officer creates a Zap with Webhooks by Zapier and copies a link into the ORK. With the app:

1. In Zapier, they make a Zap and pick the trigger **ORK: Post Sent**.
2. Zapier opens an ORK page. They sign in as usual, pick **one** kingdom or park, and approve.
3. Back in Zapier, they pick a channel from that group's list, choose where it posts, and turn the Zap on.
4. In the Planner, a person presses Send, as now. A person still taps Mark posted, because Zapier only confirms receipt.

Make, direct Discord and pasted webhook links all stay.

## Decisions for you

| # | Question | Recommendation |
|---|---|---|
| 1 | An officer leaves: does their connection stop or keep working? | **Stop it.** The Zap lives in that person's own Zapier account, usually signed in with their Facebook. If it kept working, a former officer could still change where the group's posts go. See "When someone leaves". |
| 2 | Can Zapier read posts that were already sent? | **No**, which is tighter than the proposal. Testing a Zap's posting step publishes the sample for real, so an old post could go out twice. Zapier gets a labelled made-up sample, and a real post only at the moment of Send. |
| 3 | Can the Amtgard-wide Marketing group connect too? | **Yes**, as one more separate group. The proposal says only "kingdom or park". |
| 4 | Who can see and remove connections? | **Officers and Marketing leads** of that group, the same people who manage channels now. |
| 5 | Where does the Zapier app's code live? | **This repo**, in `integrations/zapier/`. It is one trigger plus sign-in, and one test can then check that both sides agree on the post's fields. |
| 6 | Which account owns the app? | You need to name an **Amtgard account** before the pilot, with two or three admins at most. Admins can read posts in the logs (below). |

## Keeping groups separate

- A key belongs to one group and one person. Every request takes the group from the key, never from what Zapier sends.
- A channel or Zap id from Zapier is looked up **within the key's group**. Another group's id gets the same "not found" as an id that doesn't exist.
- A kingdom's key does not reach its parks or principalities. Each needs its own.
- Zapier can ask for four things only: the group's name, its active channels, start listening to a channel, stop listening.
  It can't reach drafts, calendars, members, player records or past posts, and it can't make the ORK send anything.
- Send delivers only to Zaps listening to that channel, through a connection of the same group.
- On every request and every Send, the ORK checks that:
  - Marketing is on for the group;
  - the person who approved the connection is still an officer or lead there;
  - that person isn't suspended, banned, inactive or a Legend. The officer check alone doesn't cover all of these, so this is a new check.
- The person pressing Send is checked separately, exactly as now (`ImpPlanItem::outgoing()`).

## When someone leaves

- The connection stops at the next request or Send after they lose the role. Nothing is delivered through it.
- The ORK has no scheduled jobs, so it notices when someone opens the Planner or presses Send. It then alerts the group's
  officers and leads in the ORK: "Instagram stopped sending because {name} is no longer an officer or lead. Connect it again."
- A new person connects with **their own** Zapier account and builds the Zap again. The setup can't be handed over.
- If the role comes back within 30 days (a late election entry, say), the connection works again. After that it is deleted.
- Removing a connection also asks Zapier to pause its Zaps. The ORK can't recall a post that Zapier already has.

## How it works

**Sign-in.** Zapier's standard OAuth v2 sign-in, with its extra code check (PKCE). The ORK provides an approval page, a key
endpoint and a "who am I" check. Zapier's client id, secret and return address go in `config.php`, not the repo.

- The approval page uses the normal ORK login, including the Amtgard login. It can't be shown inside another site, has the
  usual form protection, and sends people back only to Zapier's exact address.
- Approval codes work once, for one minute. Access keys last two hours and Zapier renews them. Only hashes are stored.
- One connection per person per group. Approving again replaces the keys, and running Zaps carry on.

**Existing sign-in code isn't suitable.**

- `ork_application` / `ork_application_auth`: a key stands for the whole person, not one group. Tokens are stored in plain
  text, there is no return address check, and the code that would accept them is switched off (`|| true` in `Authorization`).
- `IdpIntegration` does the opposite job: the ORK is a client of the Amtgard login, to help people claim accounts.

**Sending.** When a Zap is turned on, Zapier gives the ORK a private address for it. The ORK accepts only `hooks.zapier.com`
addresses and encrypts them with `ImpSecret`. Send posts the same fields as today's webhook.

- A channel uses one method: Discord, a pasted link, or the app. Turning on a Zap for a channel that already has another
  method is refused, with a message saying what to disconnect.
- Up to three Zaps may listen to a channel, because Zapier may briefly hold two while a Zap is edited (my assumption; the hand test checks it). The Channels page and
  the Send button show the number, so an accidental double post is visible first.
- Each Zap's result is recorded. After a partial failure, trying again goes only to the Zaps that didn't get the post.
- If Zapier says a Zap is gone (code 410), the ORK forgets it and tells the sender.

**Database.** Three new tables: connections (keys, group, who, when, last used), listening Zaps, and one result per Zap per
send. `ork_imp_plan_send.kind` gains `zapier`. Player merges, park moves, removed channels and platform changes are handled
as they are for connected channels now.

**Server.** Zapier's requests need a clean path, `/zapier/`, in `nginx.ork3.config`, plus the same CDN/WAF exemption as
`/imp-post/`. That means an image rebuild. The feature stays hidden until it is configured, and a setting lists the pilot groups.

## What Zapier's documentation says

I read the full pages on 2026-12-27, after you allowed the hosts.

| Question | Answer |
|---|---|
| Free plan? | **Probably yes, but no page says so outright.** Only apps tagged Premium need a paid plan, and private apps have a different tag, Invite Only [1]. Webhooks by Zapier is Premium [2]. Free allows one action per Zap and 100 tasks a month [3]. Facebook Pages and Instagram for Business aren't marked Premium; Bluesky is. **Test with an account whose trial has ended**, because new accounts start on a paid trial. |
| How many invites? | **Zapier contradicts itself**: 100 by email on one page [4], 200 on another [5]. Plan for 100. Public invite links have no limit but can't be revoked, so use email only. Revoking an email invite pauses that person's Zaps at once. |
| Sign-in methods? | OAuth v2, API key, basic, digest and session. Zapier prefers OAuth v2, where people approve on our own page and copy nothing [6]. |
| What can the app's owner see? | **Post captions and picture links from every kingdom.** Every request and each run's input and output is logged, and can be filtered by user email [7]. Zapier's published code hides keys and cuts run data at 3,500 characters, but has no setting to turn the logging off. I found no stated retention period. |
| Who owns the app? | A team of admins (full access) and collaborators (read-only), not one person. It is transferred by adding and removing admins [8]. |
| Rate limit? | 100 calls a minute across all users if the owner is on a Free or Professional plan, 5,000 on Team [4]. Enough for a pilot. |
| Ready-made Zap templates? | **Public or beta apps only**, not private ones [9]. The pilot relies on our wizard. |
| Public listing? | A publicly launched app with documented API; an admin with an email at our domain; a working test login for Zapier's staff; three users with live Zaps; a successful run of the trigger. Zapier replies within about a week, then 90 days in beta [10][11]. Once public, we can't restrict who installs it, though the ORK still decides who can approve a connection. Zapier also prefers a real recent item as the sample, so decision 2 might need another look then. |

Two consequences to accept before the pilot:

- **Kingdoms are separate from each other, but not from the app's admins.** Keep that list short, and say on the approval
  page that Amtgard's app admins and Zapier can see posts sent this way.
- Zapier's developer terms make whoever owns the app a "data processor" and require a privacy policy [12]. Someone who can
  speak for Amtgard should accept them.

## Tests

- **Separation, both directions:** two kingdoms, a park in each and a principality. Each key against every other group's
  channels and Zaps, at every endpoint, and Send never reaching another group's Zap.
- **Roles:** lost, returned and suspended, with Marketing turned off, between approval and use.
- **Sign-in:** reused, expired and swapped codes; wrong return address, secret or code check; replaced and removed keys.
- **Sending:** no Zap, several Zaps, partial failure, timeout, 410, and pressing Send twice.
- **By hand, with an ordinary post-trial Free account:** the whole wizard, Zapier downloading the picture, turning a Zap off
  and on, editing a live Zap, and confirming the address host. Nothing is published to the real Amtgard International page.

PHPUnit database suites run one after another.

## Order of work, once approved

1. Database, keys and approval page, with the separation tests.
2. Listening Zaps and Send.
3. The Zapier app (Platform CLI, which needs Node 22; versions pinned).
4. Channels page, wizard, guides and deploy notes.
5. Test by hand, then a pilot with two or three kingdoms by email invite.

Not included: posting on a schedule, Zapier marking a post as posted, anything Zapier could do *to* the ORK, a public listing.

## Sources

1. https://help.zapier.com/hc/en-us/articles/23415782732941-Apps-tags-in-Zapier
2. https://help.zapier.com/hc/en-us/articles/8496083355661-How-to-get-started-with-Webhooks-by-Zapier
3. https://help.zapier.com/hc/en-us/articles/32337438839565-What-s-included-in-Zapier-s-Free-plan
4. https://docs.zapier.com/integrations/quickstart/private-vs-public-integrations
5. https://docs.zapier.com/integrations/manage/sharing
6. https://docs.zapier.com/integrations/build/auth and https://docs.zapier.com/integrations/build/oauth
7. https://docs.zapier.com/integrations/build/test-monitoring, https://docs.zapier.com/integrations/reference/monitoring-tool-tutorial and the `zapier-platform-core` 19.4.0 package (`create-logger.js`)
8. https://docs.zapier.com/integrations/reference/managing-team-tutorial
9. https://docs.zapier.com/integrations/publish/zap-templates
10. https://docs.zapier.com/integrations/publish/integration-publishing-requirements
11. https://docs.zapier.com/integrations/publish/public-integration and https://docs.zapier.com/integrations/publish/integration-checks-reference
12. https://zapier.com/platform/tos

Trigger behaviour (turning on and off, 410, pausing a Zap): https://docs.zapier.com/integrations/build/hook-trigger
