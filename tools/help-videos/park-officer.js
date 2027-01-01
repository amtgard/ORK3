/**
 * "So You've Become a Park Officer": the scenes, in order.
 * Script and storyboard: docs/superpowers/specs/2027-01-01-help-video-park-officer.md
 *
 *   node tools/help-videos/park-officer.js <demo.json> <output folder>
 */
const fs = require('fs');
const { open } = require('./recorder');

(async () => {
  const demo = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const v = await open(demo, process.argv[3]);
  const { page } = v;
  const NEW = 'Quillory Thimblewick';
  const btn = (scope, text) => page.locator(`${scope} button:has-text("${text}"):visible`).first();
  const hero = (text) => page.locator(`button.pk-btn-outline:has-text("${text}")`).first();
  const tab = (name) => `.pk-tab-nav [data-pktab="${name}"]`;
  const issued = page.waitForResponse((r) => r.url().includes('selfreg_link'), { timeout: 0 }).then((r) => r.json()).catch(() => ({})); // the code's address, for the player's phone
  const park = () => v.goto('Park/profile/' + demo.park_id);

  try {
    v.card('So You’ve Become a Park Officer', 'What you can do for your park in the ORK', { opener: true, say: 'So, you’ve become a park officer. Congratulations! And thank you for stepping up. Let’s take a look at what you can do for your park in the ORK.' });
    v.card('In this video', '', { items: ['Check your access', 'Add a new player', 'Mark their waiver', 'Take attendance', 'Record an award', 'Plan and run a court', 'Ask your players with a survey', 'Keep your park page current', 'Get help any time'], say: 'We’ll check your access, add a new player, mark their waiver, and take attendance. Then we’ll record an award, run a court, send a survey, and keep your park’s page up to date. And don’t worry about remembering it all. At the end, I’ll show you where to find help, any time.' });

    // 1 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Check your access', 'Find your park and your officer tools', { say: 'Let’s start by checking your access.' });
      await v.click('a:has-text("Willowmere"):visible', 'Log in, then click your **park’s name** under your persona.', { say: 'First, let’s find your park. Log in, then click your park’s name, right under your persona.', wait: 1000 });
      await v.point([hero('Enter Attendance'), hero('Enter Awards'), hero('Admin')], 'This is your park’s page. These are your **officer buttons**. Regular players don’t see them.', { say: 'Here’s your park’s page. See these buttons? They’re your officer tools, and regular players don’t see them.' });
      await v.point('.pk-sidebar .pk-card:has(.pk-edit-officers-btn)', 'They come with your seat as **Monarch**, **Regent** or **Prime Minister**. Champion and GMR seats don’t include them.', { say: 'They come with your seat as Monarch, Regent, or Prime Minister. Champion and GMR seats don’t include them.' });
      await v.point('.pk-edit-officers-btn', 'No buttons? Ask a current park officer to seat you with this **pencil**. A Kingdom officer can do it too.', { say: 'If you don’t have them yet, don’t worry. Just ask a current park officer to seat you with this pencil. A Kingdom officer can do it, too.' });
    });

    // 2 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Add a new player', 'Let them sign themselves up', { say: 'Next, adding a new player. The best way is to let them sign themselves up.' });
      await park();
      await v.click(tab('players'), 'Someone brand new today? They can sign themselves up. Open the **Players** tab.', { say: 'Got someone brand new today? Wonderful! They can sign themselves up, and you just open the door. Start on the Players tab.' });
      await v.click('.plr-add-btn', 'Click **Create Player**.');
      v.frame('#pk-addplayer-overlay .pk-modal-box');
      await v.click('#pk-selfreg-btn', 'Don’t fill this in for them. Click **Self Registration**.', { say: 'Now, you don’t need to fill this in for them. Instead, click Self Registration, down here at the bottom.', wait: 1800 });
      v.frame('#pk-selfreg-overlay .pk-modal-box');
      const token = (await issued).token;
      await v.point('#pk-selfreg-qr-wrap', 'Have them scan this **QR code** with their own phone.', { say: 'Here’s their QR code. Have them scan it with their own phone, right there with you.' });
      await v.point('.pk-selfreg-timer-row', 'Each code signs up **one player** and lasts **15 minutes**. Get a fresh one for the next person.', { say: 'Each code signs up one player, and lasts fifteen minutes. So for the next person, just open a fresh one.' });
      v.frame(null);

      const ph = await v.phone('SelfReg/form/' + token, ['On the player’s phone', 'They see this after scanning your QR code.']);
      await ph.point(null, 'This is what the player sees: a short form that takes about a minute.', { say: 'And this is what your new player sees. It’s a short, friendly form, and it only takes about a minute.', noArrow: true });
      await ph.scrollTo('#sr-persona', 0.3);
      await ph.type('#sr-persona', NEW, 'They enter a **persona**. No persona yet? Their first name is fine.', { say: 'They enter their persona. And if they haven’t picked one yet, that’s okay! Their first name is just fine.' });
      await ph.page.fill('#sr-email', 'quillory@example.com'); await ph.page.fill('#sr-username', 'quillory');
      await ph.page.fill('#sr-password', 'willowmere1'); await ph.page.fill('#sr-confirm', 'willowmere1');
      await ph.page.evaluate(() => document.activeElement.blur()); await ph.page.waitForTimeout(900);
      await ph.scrollTo('#sr-username', 0.45);
      await ph.point(['#sr-username', '#sr-password'], 'They choose their own **username** and **password**, so you never handle either one.', { say: 'They choose their own username and password, so you never have to handle either one.' });
      await ph.tap('#sr-submit-btn', 'Then they tap **Create Account & Join**.', { say: 'Then they tap Create Account and Join.', wait: 1500 });
      if (await ph.page.locator('.wn-dismiss:visible').count()) { await ph.page.click('.wn-dismiss'); await ph.page.waitForTimeout(600); }
      await ph.page.evaluate(() => scrollTo(0, 0));
      await ph.point(null, 'Done! They’re logged in, on your park’s roster, and have their first credit.', { say: 'And that’s it! They’re logged in, they’re on your park’s roster, and they already have their first credit.', noArrow: true });
      await ph.close();

      await park();
      await v.click(hero('Enter Attendance'), 'Have they **played before**, even years ago? Then search for them instead. Click **Enter Attendance**.', { say: 'What if they’ve played before, even years ago? Welcome back! They may already have a record, so let’s look for it. Click Enter Attendance.' });
      v.frame('#pk-att-overlay .pk-modal-box');
      await v.click('#pk-att-scope-global', 'Click **Global** to search every park, not just yours.', { say: 'Click Global, to search every park, not just yours.' });
      const found = page.locator('.ui-autocomplete li:visible', { hasText: 'Briony' }).first();
      await v.type('#pk-att-player-name', 'Briony Tarn', 'Type their **persona**.', { say: 'Then type their persona.', until: found });
      await v.point(found, 'There they are. Use this record. A second one would split their credits and awards.', { say: 'There they are! So you’re all set. Just use this record, and please don’t make them a second one. That would split their credits and awards.' });
      await page.fill('#pk-att-player-name', ''); await page.keyboard.press('Tab'); await v.settle(300);
      await page.click('#pk-att-done-btn'); await v.settle(400);
      v.frame(null);

      await page.click(tab('players')); await v.settle(300);
      await v.click('.plr-add-btn', '**Last resort:** they’re new, and they can’t use a phone. Click **Create Player**.', { say: 'Now, once in a while, someone’s new, and they can’t use a phone. As a last resort, click Create Player.' });
      v.frame('#pk-addplayer-overlay .pk-modal-box');
      await v.point(['#pk-addplayer-persona', '#pk-addplayer-username'], 'Now you fill it in for them. Only **persona** and **username** are required.', { say: 'This time, you fill it in for them. All you really need is a persona and a username.' });
      await v.point('#pk-addplayer-submit', 'Click **Create Player** to save. This way doesn’t give a credit, so add them to attendance too.', { say: 'Then click Create Player to save. This way doesn’t give them a credit, so remember to add them to attendance, too.' });
      v.frame(null);
    });

    // 3 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Mark their waiver', 'Once their signed form is in your hands', { say: 'Next, let’s mark their waiver.' });
      await park();
      await v.click(tab('players'), 'Players who sign themselves up still need a **waiver**. Open the **Players** tab.', { say: 'When someone signs themselves up, they still need a waiver. So have them sign your park’s form, and once it’s in your hands, open the Players tab.' });
      const card = page.locator('#pk-tab-players a:visible, #pk-tab-players [onclick]:visible', { hasText: NEW }).first();
      await v.scrollTo(card, 0.5);
      await v.click(card, 'Click the player to open their profile.', { say: 'Then click your new player, to open their profile.', wait: 1800 });
      await v.point('.pn-badge:has-text("Needs Waiver")', 'This badge says **Needs Waiver**. Let’s fix that.', { say: 'See this yellow badge? It says Needs Waiver. Let’s take care of that.' });
      await v.click('.pn-card-edit-btn[onclick*="pnOpenAccountModal"]', 'Click the **pencil** beside Player Details.', { say: 'Click the pencil, beside Player Details.', wait: 900 });
      const field = page.locator('.pn-acct-field:has([name="Waivered"][type="radio"])').first();
      v.frame('#pn-acct-overlay .pn-modal-box', 1.3);
      await field.evaluate((el) => { // scroll only the dialog's own scrolling part, so its buttons stay put
        let b = el.parentElement; while (b && !(b.scrollHeight > b.clientHeight + 4 && /auto|scroll/.test(getComputedStyle(b).overflowY))) { b = b.parentElement; }
        b.scrollTop += el.getBoundingClientRect().top - b.getBoundingClientRect().top - b.clientHeight / 2;
      }); await v.settle(300);
      await v.click(field.locator('label', { hasText: /^\s*Waivered/ }), 'Under **Administrative**, set Waiver to **Waivered**.', { halo: field, say: 'Scroll down to Administrative. And under Waiver, choose Waivered.' });
      await v.click('#pn-acct-save', 'Click **Save Changes**.', { say: 'Then click Save Changes.', wait: 2500 });
      v.frame(null);
      await v.point('.pn-badge:has-text("Waivered")', 'Now it says **Waivered**. Keep the signed form the way your Kingdom asks.', { say: 'And now it says Waivered. Just keep the signed form the way your Kingdom asks you to, and you’re done!' });
    });

    // 4 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Take attendance', 'Every park day, for every player', { say: 'Now, let’s take attendance.' });
      await park();
      await v.click(hero('Enter Attendance'), 'Attendance earns players their class credits. Click **Enter Attendance**.', { say: 'Attendance is how your players earn their class credits, so it really matters to them. Click Enter Attendance.' });
      v.frame('#pk-att-overlay .pk-modal-box');
      await v.click('#pk-att-date-display', 'Always **check the date** first. Entering it on a later day? Click the date to change it.', { say: 'Always check the date first. If you’re catching up on a later day, just click the date to change it.' });
      await v.click(page.locator('.pk-att-cal-day:not(.pk-cal-other)', { hasText: new RegExp('^' + demo.park_day + '$') }).first(), 'Pick the day your park met.', { say: 'Then pick the day your park met.', wait: 900 });
      await v.click('#pk-att-tab-recent', 'Start with your regulars. Click **Recent Park Attendees**.', { wait: 900 });
      const plus = (i) => page.locator('#pk-att-qa-tbody tr').nth(i).locator('button').last();
      await v.click(plus(0), 'Each row remembers the class they played last. Click **+** for everyone who came.', { say: 'This is a real time saver. Each row remembers the class they played last, so just click the plus button for everyone who came.', wait: 900 });
      await v.click(plus(1), 'Keep going down the list. Each player is saved as you click.', { say: 'Keep going, right down the list. Each player is saved as you click.', wait: 900 });
      await v.click('#pk-att-tab-search', 'For anyone not on that list, click **Search**.', { say: 'For anyone who’s not on that list, click Search.' });
      await v.type('#pk-att-player-name', NEW, 'Type at least two letters of their persona.');
      await v.click(page.locator('.ui-autocomplete li:visible', { hasText: NEW }).first(), 'Click their name in the list.', { say: 'Click their name when it comes up.' });
      await v.click('#pk-att-class-select', 'Choose the **class** they played.');
      await page.keyboard.press('Escape'); await page.selectOption('#pk-att-class-select', { label: 'Warrior' }); await v.settle(200);
      await v.click('#pk-att-add-btn', 'Click **Add**.', { say: 'And click Add.', wait: 1000 });
      await v.point('#pk-att-entered-table', 'Everyone you’ve entered is listed here. The **pencil** fixes an entry, and the **X** removes it right away.', { say: 'Everyone you’ve entered shows up here. Made a mistake? No problem. The pencil fixes an entry, and the X removes it right away.' });
      await v.click('#pk-att-tab-link', 'Big turnout? Let players sign themselves in. Click **Sign-in Link**.', { say: 'Big turnout today? Let your players sign themselves in! Click Sign in Link.' });
      await v.click('#pk-att-link-online-switch .orn-online-switch', 'For an in-person park day, turn **Online?** off. On this tab it starts switched on.', { say: 'For an in-person park day, turn Online off. On this tab, it starts switched on.' });
      await v.click('#pk-att-link-gen-btn', 'Click **Generate**.', { say: 'Then click Generate.', wait: 1200 });
      await v.click('#pk-att-link-qr-btn', 'Then click **QR** to show the code.', { say: 'And click QR, to show the code.', wait: 1200 });
      v.frame('#pk-qr-overlay > div');
      await v.point('#pk-qr-overlay > div', 'Players scan it, log in, and pick their class. They show up in your attendance list.', { say: 'Your players scan it, log in, and pick their class. They’ll show up right in your attendance list.', noArrow: true });
    });

    // 5 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Record an award', 'One award, saved right away', { say: 'Next up, recording an award.' });
      await park();
      await v.click(hero('Enter Awards'), 'Giving out a single award? Click **Enter Awards**.', { say: 'This is one of the best parts of the job. To give out a single award, click Enter Awards.' });
      v.frame('#pk-award-overlay .pk-modal-box', 1.3);
      await v.type('#pk-award-player-text', 'Wren Hallowfen', 'Type the player’s persona.');
      await v.click(page.locator('#pk-award-player-results .pk-ac-item', { hasText: 'Wren Hallowfen' }).first(), 'Click their name.', { say: 'And click their name.', wait: 900 });
      await v.click('#pk-award-overlay .aw-picker-trigger', 'Open the **Award** list.', { say: 'Next, open the Award list.', wait: 700 });
      await v.type('.aw-picker-panel input:visible, [class*="aw-"] input[placeholder*="filter"]:visible', 'rose', 'This is your Kingdom’s list. Type part of the name to find an award.', { say: 'These are your Kingdom’s awards. Type part of the name to find the one you want.' });
      await v.click(page.locator('[class*="aw-"]:visible', { hasText: /^\s*Order of the Rose/ }).last(), 'Click the award.', { say: 'Then click the award.', wait: 900 });
      await v.point('#pk-award-rank-row', 'Ranks they already hold are **green**. The next one is chosen for you.', { say: 'The ranks they already hold are green, and the next one is chosen for you. Nice and easy.' });
      await v.click('#pk-award-officer-chips .pk-officer-chip', '**Given By** is whoever gave the award. Click an officer, or search for someone else.');
      await page.locator('#pk-award-note').scrollIntoViewIfNeeded(); await v.settle(200);
      await v.type('#pk-award-note', 'Runs our loaner gear table every week.', 'Add a **note** saying what it was for. It shows on their profile.', { say: 'Add a note, saying what it was for. It shows on their profile, and they’ll treasure it.', step: 3 });
      await v.click('#pk-award-save-new', 'Click **Add + New Player** to save it and start another.', { say: 'Click Add, New Player, to save it and start another.', wait: 700 });
      await page.locator('#pk-award-modal-body').evaluate((el) => { el.scrollTop = 0; });
      await v.point('#pk-award-success', 'Saved. It’s on Wren’s record now.', { say: 'Saved! It’s on Wren’s record now.' });
      await page.click('#pk-award-cancel'); await v.settle();
      v.frame(null);
    });

    // 6 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Plan and run a court', 'Many awards, recorded together', { say: 'Now for the fun part. Planning and running a court!' });
      await park();
      await v.click(tab('recommendations'), 'Your players recommend each other for awards. Open **Recommendations** to read them.', { say: 'Your players can recommend each other for awards. Open Recommendations to read what they’ve said.' });
      await v.scrollTo('#pk-tab-recommendations table', 0.6);
      await v.point('#pk-tab-recommendations .dataTables_wrapper, #pk-tab-recommendations table', 'Each one says who, which award, and why. A **court** is where you hand them out.', { say: 'Each one tells you who, which award, and why. And court is where you get to hand them out.' });
      await v.scrollTo(tab('admin'), 0.5);
      await v.click(tab('admin'), 'To plan one, open the **Admin Tasks** tab.');
      await v.scrollTo('.pk-cp-header', 0.6);
      if (await page.locator('.pk-cp-header').getAttribute('aria-expanded') !== 'true') { await v.click('.pk-cp-header', 'Click **Court Planner** to open it.', { say: 'Click Court Planner, to open it up.' }); }
      await v.scrollTo(btn('', 'Plan a Court'), 0.5);
      await v.click(btn('', 'Plan a Court'), 'Click **Plan a Court**.', { say: 'Then click Plan a Court.' });
      v.frame('#pk-cp-new-court-modal .pk-modal-box');
      await v.type('#pk-cp-new-name', demo.court_name, 'Give the court a name.', { say: 'Give your court a name.' });
      await v.click('#pk-cp-new-court-modal .pk-acct-field:has(#pk-cp-new-date) input:visible', 'Set the date.');
      v.frame(null);
      await v.click(`.flatpickr-calendar.open .flatpickr-day[aria-label="${demo.court_date}"]`, 'Pick the day of your court.');
      v.frame('#pk-cp-new-court-modal .pk-modal-box');
      await v.click(btn('#pk-cp-new-court-modal', 'Create Court'), 'Click **Create Court**.', { say: 'And click Create Court.', wait: 2200 });
      v.frame(null);
      await v.click(btn('', 'Add from Rec'), 'Your court opens as a **Draft**. Click **Add from Recs** to fill it.', { say: 'Your court opens as a draft, so there’s no pressure. Click Add from Recs to fill it.' });
      v.frame('#cp-rec-modal .cp-modal');
      const recs = page.locator('#cp-rec-list [data-rec-id]');
      await v.click(recs.nth(0), 'Click each recommendation you want to honor.', { say: 'Click each recommendation you’d like to honor.', wait: 250 });
      for (let i = 1; i < await recs.count(); i++) { await recs.nth(i).click(); }
      await page.mouse.move(3, 400); await v.settle(200);
      await v.click('#cp-rm-add-btn', 'Then click **Add**.', { wait: 2200 });
      v.frame(null);
      await v.scrollTo('#cp-award-list', 0.62);
      await v.point('#cp-award-list', 'That’s your order of court. Drag the rows to rearrange them.', { say: 'And there’s your order of court! You can drag the rows to rearrange them.', noArrow: true });
      await v.point('#cp-script-btn', '**Print Court Docs** gives your herald something to read from.');
      await v.scrollTo('#cp-hero', 0.3);
      await v.click(btn('#cp-hero', 'Publish'), 'When the list is final, click **Publish**.', { say: 'When you’re happy with the list, click Publish.' });
      v.frame('#cp-publish-modal .cp-modal');
      await v.click('#cp-publish-modal .cp-co-run', 'Choose **Run at Court** to record awards live, from a phone or laptop.', { say: 'Choose Run at Court, to record the awards live, from a phone or a laptop.', wait: 2200 });
      v.frame(null);
      await v.scrollTo('#cp-award-list', 0.6);
      await v.click('.cp-btn-grant', 'As the herald calls each award, click **Grant**. Click **Skip** if the player isn’t there.', { say: 'As your herald calls each award, click Grant. If the player isn’t there, click Skip.', way: 'down' });
      v.frame('#cp-grant-modal .cp-modal');
      await v.click('#cp-grant-confirm', 'Check the details, then click **Grant** again. Do this for each award.', { say: 'Check the details, then click Grant again. Do that for each award.', wait: 1500 });
      v.frame(null);
      while (await page.locator('.cp-btn-grant:visible').count()) { // the rest, off camera
        await page.locator('.cp-btn-grant:visible').first().click(); await v.settle(400);
        await page.click('#cp-grant-confirm'); await v.settle(1300);
      }
      await page.evaluate(() => scrollTo(0, 0)); await v.settle(300);
      await v.click('#cp-staged-indicator .cp-si-btn', 'All done? **Nothing is on anyone’s record yet.** Click **Complete Court** to record it all.', { say: 'All done? Here’s the important part. Nothing is on anyone’s record yet! Click Complete Court, to record it all.' });
      v.frame('#cp-complete-modal .cp-modal');
      await v.click('#cp-complete-opts .cp-complete-opt', 'Click **Finalize & Complete**. This can’t be undone, so check your list first.', { say: 'This can’t be undone, so take a moment to check your list. Then click Finalize and Complete.', wait: 3000 });
      v.frame(null);
      await page.evaluate(() => scrollTo(0, 0)); await v.settle(300);
      await v.point('#cp-status-badge', 'The court is **Complete**, and every award is on its player’s record.', { say: 'Your court is complete, and every award is on its player’s record. Well done!' });
    });

    // 7 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Ask with a survey', 'Find out what your players think', { say: 'Next, asking your players with a survey.' });
      await park();
      await page.click(tab('admin')); await v.settle(200);
      await v.click('a:has-text("Manage Surveys")', 'In **Admin Tasks**, click **Manage Surveys**.', { say: 'Want to know what your players think? Just ask them! In Admin Tasks, click Manage Surveys.', wait: 1200 });
      await page.evaluate(() => { // the Amtgard-wide list is real data
        const s = document.getElementById('sv-sec-ork') || [...document.querySelectorAll('.sv-list-section-title')].find((e) => /Amtgard/.test(e.textContent));
        if (s) { (s.closest('section') || s.parentElement.parentElement).classList.add('sv-hide-real'); }
      });
      await v.settle(200);
      await v.click('#sv-new-btn', 'Click **New Survey**.');
      v.frame('#sv-new-overlay > div');
      await v.type('#sv-new-title', 'Spring Quest Ideas', 'Give it a title.');
      await v.click('#sv-new-ok', 'Click **Create**. It starts as a **Draft** that players can’t see.', { say: 'And click Create. It starts as a draft that players can’t see, so take your time.', wait: 2000 });
      v.frame(null);
      await v.click('.svb-addbtn', 'Click **Add Element** to add a question.', { say: 'Click Add Element, to add a question.', wait: 800 });
      const fill = async (target, text, caption) => { await page.locator(target).first().click(); await page.keyboard.press('Control+A'); await page.keyboard.press('Delete'); await v.type(target, text, caption, { step: 3 }); };
      await fill('.svb-canvas [placeholder*="uestion"]:visible, .svb-qtitle:visible', 'What kind of quest should we run?', 'Type your question.');
      for (const [i, t] of ['A dungeon crawl', 'A murder mystery'].entries()) { if (i) { await page.locator('.svb-optlabel').nth(i).fill(t); } else { await fill('.svb-optlabel', t, 'Then fill in the answers. Everything saves as you go.'); } }
      await page.evaluate(() => document.activeElement.blur()); await v.settle(900);
      await v.click('#svb-openclose', 'Ready? Click **Open survey**.');
      await v.click('#svb-confirm-yes', 'Confirm. Once it’s open you can’t add or remove questions.', { say: 'Once it’s open, you can’t add or remove questions. So if everything looks good, go ahead and confirm.', wait: 1500 });
      await v.point('#svb-copylink', 'It now appears for your players by itself. **Copy link** lets you share it in chat as well.', { say: 'Your players will see it on their own now. And Copy link lets you share it in chat, too.' });
    });

    // 8 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Keep your page current', 'So new players can find you', { say: 'Almost there! Let’s keep your page current.' });
      await park();
      await v.click(hero('Admin'), 'New meeting spot? Click **Admin**.', { say: 'Your park’s page is how new players find you, so let’s keep it fresh. If you’ve got a new meeting spot, click Admin.' });
      v.frame('#pk-admin-overlay .kn-modal-box', 1.3);
      await v.point('#pk-admin-overlay .kn-modal-box', 'Update your address, map link, description and directions, then click **Save Details**.', { say: 'Update your address, map link, description, and directions. Then click Save Details.', noArrow: true });
      await page.keyboard.press('Escape'); await v.settle(300);
      if (await page.locator('#pk-admin-overlay .kn-modal-box').isVisible()) { await page.locator('#pk-admin-close-btn').click(); await v.settle(300); }
      v.frame(null);
      await v.point(btn('#pk-tab-about', 'Add Park Day'), '**Add Park Day** puts your regular meetings on the schedule.');
      await v.point('.pk-edit-officers-btn', 'After an election, seat the new officers with this **pencil**. Don’t vacate your own seat until the new officer is in.', { say: 'After an election, seat the new officers with this pencil. And don’t vacate your own seat until the new officer is in.' });
      await v.click(tab('reports'), 'And the **Reports** tab shows who’s active, who’s waivered, and how attendance is going.', { say: 'And the Reports tab shows you who’s active, who’s waivered, and how attendance is going.', wait: 700 });
      await v.scrollTo('#pk-tab-reports .kn-reports-grid', 0.55);
      await v.point('#pk-tab-reports .kn-reports-grid', 'Look through these once a month to catch mistakes early.', { say: 'Take a look through these once a month. It’s a great way to catch mistakes early.', noArrow: true });
    });

    // 9 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Get help any time', 'The instructions are built in', { say: 'One last thing. Getting help, any time you need it.' });
      await park();
      await page.click(tab('admin')); await v.settle(300);
      await v.click('#pk-tab-admin .orkdoc-help-btn', 'See a small **book button**? Click it for help with that part of the page.', { say: 'And if you ever get stuck, look for this little book button. Click it, for help with that part of the page.', wait: 1500 });
      await v.point('.orkdoc-modal:visible, .orkdoc-dialog:visible, [class*="orkdoc"][role="dialog"]:visible', 'It opens the matching article in the **ORK Documentation**.', { say: 'It opens the matching article in the ORK Documentation. So you’re never on your own.', noArrow: true });
    });

    v.card('You’re ready', 'Thank you for serving your park.', { closer: true, say: 'And you’re ready! Let new players sign themselves up. Search for anyone who’s played before. Mark their waiver once it’s signed. Check the date before you take attendance, and the list before you complete a court. And click the book button whenever you’re stuck. Thank you for serving your park. Have a great time out there!', items: ['Let new players sign themselves up', 'Search for anyone who has played before', 'Mark their waiver once it’s signed', 'Check the date before you take attendance', 'Check the list before you complete a court', 'Click the book button when you’re stuck'] });
  } catch (e) {
    await page.screenshot({ path: process.argv[3] + '/FAILED.png' });
    console.error(e.message.split('\n').slice(0, 6).join('\n')); process.exitCode = 1;
  }
  await v.close();
})();
