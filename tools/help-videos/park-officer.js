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
  const park = () => v.goto('Park/profile/' + demo.park_id);

  try {
    v.card('So You’ve Become a Park Officer', 'What you can do for your park in the ORK', { opener: true });
    v.card('In this video', '', { items: ['Check your access', 'Add a new player', 'Take attendance', 'Record an award', 'Plan and run a court', 'Ask your players with a survey', 'Keep your park page current', 'Get help any time'] });

    // 1 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Check your access', 'Find your park and your officer tools');
      await v.click('a:has-text("Willowmere"):visible', 'Log in, then click your **park’s name** under your persona.', { wait: 1000 });
      await v.point([hero('Enter Attendance'), hero('Enter Awards'), hero('Admin')], 'This is your park’s page. These are your **officer buttons**. Regular players don’t see them.');
      await v.point('.pk-sidebar .pk-card:has(.pk-edit-officers-btn)', 'They come with your seat as **Monarch**, **Regent** or **Prime Minister**. Champion and GMR seats don’t include them.');
      await v.point('.pk-edit-officers-btn', 'No buttons? Ask a current park officer to seat you with this **pencil**. A Kingdom officer can do it too.');
    });

    // 2 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Add a new player', 'Search first, then create');
      await v.click(hero('Enter Attendance'), 'Someone new today? First, check that they aren’t already in the ORK. Click **Enter Attendance**.');
      v.frame('#pk-att-overlay .pk-modal-box');
      await v.click('#pk-att-scope-global', 'Click **Global** to search every park, not just yours.');
      await v.type('#pk-att-player-name', NEW, 'Type their persona. They may have played at another park, or years ago.');
      await v.point('#pk-att-player-name', 'Nobody comes up, so this player needs a record. A duplicate would split their credits and awards.');
      await page.fill('#pk-att-player-name', ''); await page.keyboard.press('Tab'); await v.settle(300);
      await v.click('#pk-att-done-btn', 'Click **Done** to close the window.');
      v.frame(null);
      await v.click(tab('players'), 'Open the **Players** tab.');
      await v.click('.plr-add-btn', 'Click **Create Player**.');
      v.frame('#pk-addplayer-overlay .pk-modal-box');
      await v.type('#pk-addplayer-persona', NEW, 'Enter their **persona**, the name they use in the game.');
      await v.type('#pk-addplayer-username', 'quillory', 'Give them a **username** of at least 4 characters. They will log in with it.');
      await v.point('.plr-field:has([name="pk-addplayer-waivered"])', 'Everything else is optional. If you hold their signed waiver, mark them **Waivered**.');
      await v.point('#pk-selfreg-btn', 'Do they have their phone with them? **Self Registration** shows a code, and they fill this in themselves.');
      await v.click('#pk-addplayer-submit', 'Click **Create Player**. Their record is ready.', { wait: 2500 });
      v.frame(null);
    });

    // 3 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Take attendance', 'Every park day, for every player');
      await park();
      await v.click(hero('Enter Attendance'), 'Attendance earns players their class credits. Click **Enter Attendance**.');
      v.frame('#pk-att-overlay .pk-modal-box');
      await v.click('#pk-att-date-display', 'Always **check the date** first. Entering it on a later day? Click the date to change it.');
      await v.click(page.locator('.pk-att-cal-day:not(.pk-cal-other)', { hasText: new RegExp('^' + demo.park_day + '$') }).first(), 'Pick the day your park met.', { wait: 900 });
      await v.click('#pk-att-tab-recent', 'Start with your regulars. Click **Recent Park Attendees**.', { wait: 900 });
      const plus = (i) => page.locator('#pk-att-qa-tbody tr').nth(i).locator('button').last();
      await v.click(plus(0), 'Each row remembers the class they played last. Click **+** for everyone who came.', { wait: 900 });
      await v.click(plus(1), 'Keep going down the list. Each player is saved as you click.', { wait: 900 });
      await v.click('#pk-att-tab-search', 'For anyone not on that list, click **Search**.');
      await v.type('#pk-att-player-name', NEW, 'Type at least two letters of their persona.');
      await v.click(page.locator('.ui-autocomplete li:visible', { hasText: NEW }).first(), 'Click their name in the list.');
      await v.click('#pk-att-class-select', 'Choose the **class** they played.');
      await page.keyboard.press('Escape'); await page.selectOption('#pk-att-class-select', { label: 'Warrior' }); await v.settle(200);
      await v.click('#pk-att-add-btn', 'Click **Add**.', { wait: 1000 });
      await v.point('#pk-att-entered-table', 'Everyone you’ve entered is listed here. The **pencil** fixes an entry, and the **X** removes it right away.');
      await v.click('#pk-att-tab-link', 'Big turnout? Let players sign themselves in. Click **Sign-in Link**.');
      await v.click('#pk-att-link-online-switch .orn-online-switch', 'For an in-person park day, turn **Online?** off. On this tab it starts switched on.');
      await v.click('#pk-att-link-gen-btn', 'Click **Generate**.', { wait: 1200 });
      await v.click('#pk-att-link-qr-btn', 'Then click **QR** to show the code.', { wait: 1200 });
      v.frame('#pk-qr-overlay > div');
      await v.point('#pk-qr-overlay > div', 'Players scan it, log in, and pick their class. They show up in your attendance list.', { noArrow: true });
    });

    // 4 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Record an award', 'One award, saved right away');
      await park();
      await v.click(hero('Enter Awards'), 'Giving out a single award? Click **Enter Awards**.');
      v.frame('#pk-award-overlay .pk-modal-box', 1.3);
      await v.type('#pk-award-player-text', 'Wren Hallowfen', 'Type the player’s persona.');
      await v.click(page.locator('#pk-award-player-results .pk-ac-item', { hasText: 'Wren Hallowfen' }).first(), 'Click their name.', { wait: 900 });
      await v.click('#pk-award-overlay .aw-picker-trigger', 'Open the **Award** list.', { wait: 700 });
      await v.type('.aw-picker-panel input:visible, [class*="aw-"] input[placeholder*="filter"]:visible', 'rose', 'This is your Kingdom’s list. Type part of the name to find an award.');
      await v.click(page.locator('[class*="aw-"]:visible', { hasText: /^\s*Order of the Rose/ }).last(), 'Click the award.', { wait: 900 });
      await v.point('#pk-award-rank-row', 'Ranks they already hold are **green**. The next one is chosen for you.');
      await v.click('#pk-award-officer-chips .pk-officer-chip', '**Given By** is whoever gave the award. Click an officer, or search for someone else.');
      await page.locator('#pk-award-note').scrollIntoViewIfNeeded(); await v.settle(200);
      await v.type('#pk-award-note', 'Runs our loaner gear table every week.', 'Add a **note** saying what it was for. It shows on their profile.', { step: 3 });
      await v.click('#pk-award-save-new', 'Click **Add + New Player** to save it and start another.', { wait: 700 });
      await page.locator('#pk-award-modal-body').evaluate((el) => { el.scrollTop = 0; });
      await v.point('#pk-award-success', 'Saved. It’s on Wren’s record now.');
      await page.click('#pk-award-cancel'); await v.settle();
      v.frame(null);
    });

    // 5 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Plan and run a court', 'Many awards, recorded together');
      await park();
      await v.click(tab('recommendations'), 'Your players recommend each other for awards. Open **Recommendations** to read them.');
      await v.scrollTo('#pk-tab-recommendations table', 0.6);
      await v.point('#pk-tab-recommendations .dataTables_wrapper, #pk-tab-recommendations table', 'Each one says who, which award, and why. A **court** is where you hand them out.');
      await v.scrollTo(tab('admin'), 0.5);
      await v.click(tab('admin'), 'To plan one, open the **Admin Tasks** tab.');
      await v.scrollTo('.pk-cp-header', 0.6);
      if (await page.locator('.pk-cp-header').getAttribute('aria-expanded') !== 'true') { await v.click('.pk-cp-header', 'Click **Court Planner** to open it.'); }
      await v.scrollTo(btn('', 'Plan a Court'), 0.5);
      await v.click(btn('', 'Plan a Court'), 'Click **Plan a Court**.');
      v.frame('#pk-cp-new-court-modal .pk-modal-box');
      await v.type('#pk-cp-new-name', demo.court_name, 'Give the court a name.');
      await v.click('#pk-cp-new-court-modal .pk-acct-field:has(#pk-cp-new-date) input:visible', 'Set the date.');
      v.frame(null);
      await v.click(`.flatpickr-calendar.open .flatpickr-day[aria-label="${demo.court_date}"]`, 'Pick the day of your court.');
      v.frame('#pk-cp-new-court-modal .pk-modal-box');
      await v.click(btn('#pk-cp-new-court-modal', 'Create Court'), 'Click **Create Court**.', { wait: 2200 });
      v.frame(null);
      await v.click(btn('', 'Add from Rec'), 'Your court opens as a **Draft**. Click **Add from Recs** to fill it.');
      v.frame('#cp-rec-modal .cp-modal');
      const recs = page.locator('#cp-rec-list [data-rec-id]');
      await v.click(recs.nth(0), 'Click each recommendation you want to honor.', { wait: 250 });
      for (let i = 1; i < await recs.count(); i++) { await recs.nth(i).click(); }
      await page.mouse.move(3, 400); await v.settle(200);
      await v.click('#cp-rm-add-btn', 'Then click **Add**.', { wait: 2200 });
      v.frame(null);
      await v.scrollTo('#cp-award-list', 0.62);
      await v.point('#cp-award-list', 'That’s your order of court. Drag the rows to rearrange them.', { noArrow: true });
      await v.point('#cp-script-btn', '**Print Court Docs** gives your herald something to read from.');
      await v.scrollTo('#cp-hero', 0.3);
      await v.click(btn('#cp-hero', 'Publish'), 'When the list is final, click **Publish**.');
      v.frame('#cp-publish-modal .cp-modal');
      await v.click('#cp-publish-modal .cp-co-run', 'Choose **Run at Court** to record awards live, from a phone or laptop.', { wait: 2200 });
      v.frame(null);
      await v.scrollTo('#cp-award-list', 0.6);
      await v.click('.cp-btn-grant', 'As the herald calls each award, click **Grant**. Click **Skip** if the player isn’t there.', { way: 'down' });
      v.frame('#cp-grant-modal .cp-modal');
      await v.click('#cp-grant-confirm', 'Check the details, then click **Grant** again. Do this for each award.', { wait: 1500 });
      v.frame(null);
      while (await page.locator('.cp-btn-grant:visible').count()) { // the rest, off camera
        await page.locator('.cp-btn-grant:visible').first().click(); await v.settle(400);
        await page.click('#cp-grant-confirm'); await v.settle(1300);
      }
      await page.evaluate(() => scrollTo(0, 0)); await v.settle(300);
      await v.click('#cp-staged-indicator .cp-si-btn', 'All done? **Nothing is on anyone’s record yet.** Click **Complete Court** to record it all.');
      v.frame('#cp-complete-modal .cp-modal');
      await v.click('#cp-complete-opts .cp-complete-opt', 'Click **Finalize & Complete**. This can’t be undone, so check your list first.', { wait: 3000 });
      v.frame(null);
      await page.evaluate(() => scrollTo(0, 0)); await v.settle(300);
      await v.point('#cp-status-badge', 'The court is **Complete**, and every award is on its player’s record.');
    });

    // 6 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Ask with a survey', 'Find out what your players think');
      await park();
      await page.click(tab('admin')); await v.settle(200);
      await v.click('a:has-text("Manage Surveys")', 'In **Admin Tasks**, click **Manage Surveys**.', { wait: 1200 });
      await page.evaluate(() => { // the Amtgard-wide list is real data
        const s = document.getElementById('sv-sec-ork') || [...document.querySelectorAll('.sv-list-section-title')].find((e) => /Amtgard/.test(e.textContent));
        if (s) { (s.closest('section') || s.parentElement.parentElement).classList.add('sv-hide-real'); }
      });
      await v.settle(200);
      await v.click('#sv-new-btn', 'Click **New Survey**.');
      v.frame('#sv-new-overlay > div');
      await v.type('#sv-new-title', 'Spring Quest Ideas', 'Give it a title.');
      await v.click('#sv-new-ok', 'Click **Create**. It starts as a **Draft** that players can’t see.', { wait: 2000 });
      v.frame(null);
      await v.click('.svb-addbtn', 'Click **Add Element** to add a question.', { wait: 800 });
      const fill = async (target, text, caption) => { await page.locator(target).first().click(); await page.keyboard.press('Control+A'); await page.keyboard.press('Delete'); await v.type(target, text, caption, { step: 3 }); };
      await fill('.svb-canvas [placeholder*="uestion"]:visible, .svb-qtitle:visible', 'What kind of quest should we run?', 'Type your question.');
      for (const [i, t] of ['A dungeon crawl', 'A murder mystery'].entries()) { if (i) { await page.locator('.svb-optlabel').nth(i).fill(t); } else { await fill('.svb-optlabel', t, 'Then fill in the answers. Everything saves as you go.'); } }
      await page.evaluate(() => document.activeElement.blur()); await v.settle(900);
      await v.click('#svb-openclose', 'Ready? Click **Open survey**.');
      await v.click('#svb-confirm-yes', 'Confirm. Once it’s open you can’t add or remove questions.', { wait: 1500 });
      await v.point('#svb-copylink', 'It now appears for your players by itself. **Copy link** lets you share it in chat as well.');
    });

    // 7 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Keep your page current', 'So new players can find you');
      await park();
      await v.click(hero('Admin'), 'New meeting spot? Click **Admin**.');
      v.frame('#pk-admin-overlay .kn-modal-box', 1.3);
      await v.point('#pk-admin-overlay .kn-modal-box', 'Update your address, map link, description and directions, then click **Save Details**.', { noArrow: true });
      await page.keyboard.press('Escape'); await v.settle(300);
      if (await page.locator('#pk-admin-overlay .kn-modal-box').isVisible()) { await page.locator('#pk-admin-close-btn').click(); await v.settle(300); }
      v.frame(null);
      await v.point(btn('#pk-tab-about', 'Add Park Day'), '**Add Park Day** puts your regular meetings on the schedule.');
      await v.point('.pk-edit-officers-btn', 'After an election, seat the new officers with this **pencil**. Don’t vacate your own seat until the new officer is in.');
      await v.click(tab('reports'), 'And the **Reports** tab shows who’s active, who’s waivered, and how attendance is going.', { wait: 700 });
      await v.scrollTo('#pk-tab-reports .kn-reports-grid', 0.55);
      await v.point('#pk-tab-reports .kn-reports-grid', 'Look through these once a month to catch mistakes early.', { noArrow: true });
    });

    // 8 ------------------------------------------------------------------------
    await v.scene(async () => {
      v.chapter('Get help any time', 'The instructions are built in');
      await park();
      await page.click(tab('admin')); await v.settle(300);
      await v.click('#pk-tab-admin .orkdoc-help-btn', 'See a small **book button**? Click it for help with that part of the page.', { wait: 1500 });
      await v.point('.orkdoc-modal:visible, .orkdoc-dialog:visible, [class*="orkdoc"][role="dialog"]:visible', 'It opens the matching article in the **ORK Documentation**.', { noArrow: true });
    });

    v.card('You’re ready', 'Thank you for serving your park.', { closer: true, items: ['Search before you create a player', 'Check the date before you take attendance', 'Check the list before you complete a court', 'Click the book button when you’re stuck'] });
  } catch (e) {
    await page.screenshot({ path: process.argv[3] + '/FAILED.png' });
    console.error(e.message.split('\n').slice(0, 6).join('\n')); process.exitCode = 1;
  }
  await v.close();
})();
