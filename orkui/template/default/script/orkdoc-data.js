/* ORK Documentation content: articles (ORKDOC_DATA) and the task index (ORKDOC_TASKS).
   Static file, lazy-loaded by docs_modal.tpl on first open (or prefetched on idle / #help deep links).
   Must assign window.ORKDOC_DATA and window.ORKDOC_TASKS. No PHP here: served as-is. */
/* ========== ORK Documentation Data ========== */
window.ORKDOC_DATA = {
    sections: [
        {
          id: 'getting-started',
          title: 'Getting Started',
          icon: 'fas fa-rocket',
          articles: [
            {
              id: 'welcome',
              title: 'Welcome to the ORK',
              audience: 'player',
              related: ['logging-in', 'forgot-password', 'search', 'navigation', 'glossary', 'viewing-profile', 'waivers-dues', 'how-attendance-works'],
              body: '<h2>Welcome to the Online Record Keeper</h2>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Stuck on a word like <em>PM</em>, <em>persona</em>, <em>ladder award</em>, <em>Corpora</em> (a kingdom&rsquo;s governing document), <em>Calendar Item</em> or <em>Paragon</em>? The <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary of Amtgard &amp; ORK Terms</a> explains the jargon in plain language.</blockquote>' +
                '<h3>Park and Kingdom in One Sentence Each</h3>' +
                '<ul>' +
                '<li>A <strong>park</strong> is your local group, the one that meets for park days near you (a <strong>park day</strong> is a regular meeting). Your profile shows your home park.</li>' +
                '<li>A <strong>kingdom</strong> is a larger region made up of many parks. Your park belongs to exactly one kingdom, and your home park and kingdom also appear as quick links in the top bar when you are logged in.</li>' +
                '</ul>' +
                '<p>Other words you will hear, such as <strong>PM</strong> (Prime Minister, the officer who keeps records and attendance), <strong>GMR</strong> (Guildmaster of Reeves), <strong>Monarch</strong>, <strong>Regent</strong>, <strong>Champion</strong>, <strong>credits</strong>, <strong>dues</strong> and <strong>persona</strong>, are all defined in the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary of Amtgard &amp; ORK Terms</a>.</p>' +
                '<h3>Your First Week: A Checklist</h3>' +
                '<p>New to Amtgard and the ORK? You do not need to read everything. Work down this list:</p>' +
                '<ol>' +
                '<li><strong>Find your own profile.</strong> Use the magnifying glass in the top bar, type your persona, and click your name. Check that the spelling is right (see <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a>). Spelling wrong? If you can already log in, fix it yourself with the pencil on the Player Details card; if you cannot log in yet, ask a park officer to correct it. Not there? Ask your park officers.</li>' +
                '<li><strong>Get your login.</strong> Your park officers create your account, or show you the park&rsquo;s Self-Registration QR code so you can create your own record on your phone. Either way, ask them for your username and for help setting a password (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>).</li>' +
                '<li><strong>Log in and look around.</strong> Open your profile and check your persona, home park and attendance (see <a href="#help/viewing-profile" class="orkdoc-xref" data-doc="viewing-profile">Viewing Your Profile</a>).</li>' +
                '<li><strong>Make it yours.</strong> Add a photo and your pronouns, and check that your email is correct (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>).</li>' +
                '<li><strong>Check your waiver.</strong> Your profile shows <strong>Waivered</strong> or <strong>Needs Waiver</strong> (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</li>' +
                '<li><strong>Find your next park day.</strong> Open your park&rsquo;s page and look for <strong>Next Park Day</strong> (see <a href="#help/park-schedule" class="orkdoc-xref" data-doc="park-schedule">Park Schedule &amp; Park Days</a>).</li>' +
                '</ol>' +
                '<p>The <strong>ORK</strong> (Online Record Keeper) is the official record-keeping system for <strong>Amtgard</strong>, an international live-action roleplaying (LARP) organization where players participate in foam-weapon combat, arts and sciences, and community building.</p>' +
                '<p>The ORK tracks the essential records that make Amtgard work:</p>' +
                '<ul>' +
                '<li><strong>Players</strong> &mdash; Every Amtgard participant has a player profile with their persona name, awards, and history</li>' +
                '<li><strong>Kingdoms &amp; Parks</strong> &mdash; Amtgard is organized into kingdoms (large regional chapters) and parks (local chapters that hold regular game days)</li>' +
                '<li><strong>Attendance</strong> &mdash; Your attendance at park days and events earns class credits that advance your character</li>' +
                '<li><strong>Awards</strong> &mdash; Honors given by the monarchy for achievements in combat, arts, service, and more</li>' +
                '<li><strong>Events</strong> &mdash; Tournaments, feasts, quests, and multi-day gatherings hosted by parks and kingdoms</li>' +
                '</ul>' +
                '<h3>What Can You Do on the ORK?</h3>' +
                '<p>Without logging in, you can browse kingdoms, search for players, and view public profiles. Once you log in, you unlock the full experience:</p>' +
                '<ul>' +
                '<li>View and edit your own player profile</li>' +
                '<li>Recommend players for awards</li>' +
                '<li>RSVP to upcoming events</li>' +
                '<li>Access reports like Knights &amp; Masters, Top Parks, and Class Masters</li>' +
                '<li>Manage your park or kingdom (if you hold an officer position)</li>' +
                '</ul>' +
                '<p>A few shareable pages are open to everyone, no login needed: the <strong>Amtgard Week in Review</strong> recap and its <strong>Platform Trends</strong>, <a href="#help/live-attendance" class="orkdoc-xref" data-doc="live-attendance">Live Attendance</a>, and the weekly <a href="#help/weather" class="orkdoc-xref" data-doc="weather">Amtgard Weather</a> page. When you paste a link to an ORK player, park, kingdom, event, or recap page into Discord, Facebook, or a chat app, it unfurls as a preview card with that page\'s name, details, and heraldry or photo.</p>' +
                '<h3>Where Should I Start?</h3>' +
                '<ul>' +
                '<li><strong>I have a login:</strong> read <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>, then <a href="#help/viewing-profile" class="orkdoc-xref" data-doc="viewing-profile">Viewing Your Profile</a> to check that your persona, park, and attendance look right.</li>' +
                '<li><strong>I do not have a login yet:</strong> you cannot sign yourself up from the login page. Ask an officer at your park (usually the Prime Minister) to create your account, or to show you the Self-Registration QR code, a one-time code you scan with your phone to create your own account (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>).</li>' +
                '<li><strong>I forgot my password or cannot get in:</strong> see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>.</li>' +
                '<li><strong>I am looking for a person, park, or kingdom:</strong> see <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a>.</li>' +
                '<li><strong>I am an officer:</strong> your tools live on your park or kingdom page; start with <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>.</li>' +
                '</ul>' +
                '<h3>Coming Back After a Long Time Away</h3>' +
                '<p>If you played years ago, you most likely still have a record. Do not make a new one: search for your old persona with the <strong>Search Players</strong> page (it includes inactive players), then see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a> for how an officer gets you back in when the old email is gone.</p>' +
                '<h3>What Has Changed Recently</h3>' +
                '<p>The release notes (click the version number in the footer) list every release, newest first. The headlines of the 3.5 releases:</p>' +
                '<ul>' +
                '<li><strong>3.5.0 Dragon</strong> &mdash; redesigned player, kingdom and park profiles, a rollup calendar of events and park days, and RSVPs.</li>' +
                '<li><strong>3.5.1 Owl</strong> &mdash; dark mode, with light, dark and automatic settings (see <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">Dark Mode</a>).</li>' +
                '<li><strong>3.5.2 Mask</strong> &mdash; Design My Profile, supporting award recommendations with a +1, custom title aliases, and park-level merging of duplicate players.</li>' +
                '<li><strong>3.5.3 Rose</strong> &mdash; event planning workspace, Sign-In Link QR codes and Self-Registration for newcomers, hero banners, and a smarter calendar.</li>' +
                '<li><strong>3.5.4 Walker</strong> &mdash; qualification tests (Reeve&rsquo;s and Corpora; the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a> explains what the Corpora is) taken inside the ORK.</li>' +
                '<li><strong>3.5.5 Hydra</strong> &mdash; up to six signed-in devices, Log Out Everywhere, one shared table toolbar (see <a href="#help/working-with-tables" class="orkdoc-xref" data-doc="working-with-tables">Working with Tables</a>), and a new ORK logo.</li>' +
                '<li><strong>3.5.6 Crown</strong> &mdash; Court Planner, the Recommendations Manager, Smart Court, and Legend (In Memoriam) records.</li>' +
                '<li><strong>3.5.7 Garber</strong> &mdash; surveys and bonus credits.</li>' +
                '<li><strong>3.5.8 Dragon II</strong> &mdash; the Scrollery, which prints award certificates.</li>' +
                '</ul>' +
                '<p>The release notes only reach back to 3.5.0; this article cannot tell you what changed before that.</p>' +
                '<h3>Minors and Families</h3>' +
                '<p>Younger players and their parents are welcome to use the ORK, and a minor has the same kind of profile as everyone else. The ORK has no age, birth date or guardian field. What it stores is the usual profile: persona, username, optional legal name and email, park, attendance and awards, plus a <strong>Waivered</strong> or <strong>Needs Waiver</strong> badge. Any minimum age, who signs for a minor, and what paperwork is needed are decided by your kingdom and park, not by the ORK, so ask your park officers.</p>' +
                '<p><strong>Who can see a young player&rsquo;s real name and email?</strong> Visitors who are not logged in never can. Other logged-in players only can if the player allows it. Officers of the player&rsquo;s home park (Monarch, Regent and Prime Minister) and the kingdom officers and ORK Administrators above them always can, even with Restrict turned on. To keep the legal name away from park officers too, leave the <strong>Given Name</strong> and <strong>Surname</strong> boxes blank.</p>' +
                '<p><strong>Can a stranger find a child by legal name?</strong> The <strong>Search Players</strong> page works without logging in and can match legal names unless the player has restricted them. The steps to prevent that are in the <em>Privacy Checklist</em> in <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>. Even then, the persona, park and attendance are public. See also <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>.</p>' +
                '<h3>On a Phone</h3>' +
                '<p>You can use the ORK in your phone&rsquo;s web browser. Wide tables scroll sideways, and the top bar shortens so that a home icon takes you back to the front page. Light and dark themes both work on a phone (see <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">Dark Mode</a>). Searching a roster or report on a phone is covered in <a href="#help/working-with-tables" class="orkdoc-xref" data-doc="working-with-tables">Working with Tables</a>.</p>' +
                '<h3>Parents: Start Here</h3>' +
                '<p>The privacy answers for younger players live in one place each, so you do not have to hunt through several articles:</p>' +
                '<ul>' +
                '<li><strong>What is stored and who can see a legal name</strong> &mdash; the <em>Minors and Families</em> section above.</li>' +
                '<li><strong>The step-by-step settings to tap</strong> &mdash; the Privacy Checklist for a New or Younger Player in <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>. Treat that checklist as the single, authoritative version.</li>' +
                '<li><strong>Waivers, who signs for a minor</strong> &mdash; <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>. Those rules are set by your kingdom and park, not the ORK.</li>' +
                '<li><strong>Setting up the first login</strong> &mdash; <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>.</li>' +
                '</ul>' +
                '<h3>Keeping Up with Changes</h3>' +
                '<p>The ORK is updated regularly. The first time you log in after a new release, a <strong>What&rsquo;s New on the ORK?</strong> window lists the highlights. Click <strong>Got it!</strong> to close it, or <strong>See the Full Release Notes</strong> for every change in that release and earlier ones. You can return to the release notes at any time by clicking the <strong>ORK version number</strong> in the footer at the bottom of every page.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> New to Amtgard? Visit <a href="https://play.amtgard.com" target="_blank">play.amtgard.com</a> to find a chapter near you and start playing!</blockquote>'
            },
            {
              id: 'glossary',
              title: 'Glossary of Amtgard & ORK Terms',
              audience: 'player',
              related: ['welcome', 'how-attendance-works', 'amtgard-classes', 'understanding-awards', 'understanding-units', 'principalities', 'waivers-dues', 'permissions'],
              body: '<h2>Glossary of Amtgard &amp; ORK Terms</h2>' +
                '<p>Amtgard and the ORK use a lot of short words and initials that officers take for granted. If a word in the help articles or on a page stops you, look it up here. Each entry points to the article that explains it in full.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Kingdoms run things a little differently. This glossary describes how the ORK uses each word; your kingdom&rsquo;s governing documents (often called the <strong>Corpora</strong>) have the final say on local rules and duties.</blockquote>' +
                '<h3>You and Your Records</h3>' +
                '<ul>' +
                '<li><strong>Persona</strong> &mdash; The character name you play under, such as the name on your profile and in attendance lists. Searching in the ORK is by persona name.</li>' +
                '<li><strong>Mundane name</strong> &mdash; Your real-life (legal) name. You can hide it from others with <strong>Restrict Mundane Name Visibility</strong> (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>).</li>' +
                '<li><strong>Username</strong> &mdash; What you type to log in. It is usually not the same as your persona (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>).</li>' +
                '<li><strong>Waiver</strong> &mdash; The liability form you sign at your park. Your profile shows <strong>Waivered</strong> or <strong>Needs Waiver</strong>; officers update it (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</li>' +
                '<li><strong>Dues</strong> &mdash; Periodic membership payments to a park or kingdom. Your profile shows <strong>Dues Paid</strong> or <strong>Dues Expired</strong> (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</li>' +
                '<li><strong>Suspended / penalty box</strong> &mdash; Account states set by officers that stop a person from signing in to the ORK (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>).</li>' +
                '<li><strong>Legend (In Memoriam)</strong> &mdash; The status given to the record of a player who has passed away. The profile becomes a memorial and the login is closed (see <a href="#help/understanding-awards" class="orkdoc-xref" data-doc="understanding-awards">Understanding Awards</a>).</li>' +
                '</ul>' +
                '<h3>Where You Play</h3>' +
                '<ul>' +
                '<li><strong>Park</strong> &mdash; Your local chapter, which holds regular game days. Every player has a home park (see <a href="#help/park-overview" class="orkdoc-xref" data-doc="park-overview">Park Profile Overview</a>).</li>' +
                '<li><strong>Park day</strong> &mdash; A regularly scheduled gathering of a park, usually with battlegames. Parks list theirs on their profile (see <a href="#help/park-schedule" class="orkdoc-xref" data-doc="park-schedule">Park Schedule &amp; Park Days</a>).</li>' +
                '<li><strong>Kingdom</strong> &mdash; A large regional chapter made up of parks (see <a href="#help/kingdom-overview" class="orkdoc-xref" data-doc="kingdom-overview">Kingdom Profile Overview</a>).</li>' +
                '<li><strong>Principality</strong> &mdash; A smaller group of parks inside a larger kingdom, with its own officers. It has its own page in the ORK (see <a href="#help/principalities" class="orkdoc-xref" data-doc="principalities">Principalities</a>).</li>' +
                '<li><strong>Shire, barony, duchy, grand duchy</strong> &mdash; Traditional names some kingdoms use for their local or regional groups and for the officers who run them. In the ORK these groups appear as parks (or principalities); ask your kingdom officers what the local name means.</li>' +
                '<li><strong>Event</strong> &mdash; A tournament, feast, quest, or multi-day gathering that a park or kingdom hosts (see <a href="#help/events-overview" class="orkdoc-xref" data-doc="events-overview">Events Overview</a>).</li>' +
                '<li><strong>Gate</strong> (or <strong>troll</strong>) &mdash; Where people arrive at an event, pay and sign in. The ORK&rsquo;s check-in screen for it is called <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a>.</li>' +
                '<li><strong>Calendar Item</strong> &mdash; A lightweight entry on a park or kingdom calendar, such as a reminder, a deadline or an officer meeting. It has no RSVPs or sign-ins, unlike an event (see <a href="#help/kingdom-events" class="orkdoc-xref" data-doc="kingdom-events">Kingdom Events &amp; Calendar</a>).</li>' +
                '<li><strong>Unit</strong> &mdash; A player-created group, either a <strong>company</strong> (a fighting or social group; its creator is the Captain) or a <strong>household</strong> (a social or family group; its creator is the Lord). Units are separate from your park and kingdom (see <a href="#help/understanding-units" class="orkdoc-xref" data-doc="understanding-units">Understanding Units</a>).</li>' +
                '</ul>' +
                '<h3>Officers and Offices</h3>' +
                '<p>Parks and kingdoms elect or appoint officers. These are the offices the ORK lists for a park or kingdom. The one-line descriptions are the usual meaning; your kingdom&rsquo;s Corpora spells out the exact duties.</p>' +
                '<ul>' +
                '<li><strong>Monarch</strong> &mdash; The head officer of a park or kingdom.</li>' +
                '<li><strong>Regent</strong> &mdash; The Monarch&rsquo;s deputy and second officer.</li>' +
                '<li><strong>PM (Prime Minister)</strong> &mdash; The officer who keeps the books and records, including attendance (see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>).</li>' +
                '<li><strong>Champion</strong> &mdash; The officer who looks after the combat side of the game, such as tournaments and battlegame organization.</li>' +
                '<li><strong>GMR (Guildmaster of Reeves)</strong> &mdash; The officer in charge of the reeves, who referee games and keep them fair. A <strong>Reeve</strong> is a referee, and also one of the classes in<a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>.</li>' +
                '<li><strong>Scribe</strong> &mdash; Whoever letters scrolls by hand in your kingdom. It is a local job, not an ORK role: being a scribe gives no access in the ORK (see <a href="#help/officer-scroll-printing" class="orkdoc-xref" data-doc="officer-scroll-printing">Printing Scrolls as an Officer</a>).</li>' +
                '</ul>' +
                '<p>What each officer can do in the ORK depends on the permission they were given, not just the title (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>).</p>' +
                '<h3>Playing and Progressing</h3>' +
                '<ul>' +
                '<li><strong>Attendance</strong> &mdash; The record that you took part on a given day. Each entry notes the class you played (see <a href="#help/how-attendance-works" class="orkdoc-xref" data-doc="how-attendance-works">How Attendance Works</a>).</li>' +
                '<li><strong>Class</strong> &mdash; The role you play on the field, such as Warrior, Wizard, or Peasant (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>).</li>' +
                '<li><strong>Credit</strong> &mdash; One credit is earned in a class per day of attendance. Credits add up to class levels. <strong>Bonus credits</strong> are credits granted for something other than attendance, and they count toward levels too (see <a href="#help/bonus-credits" class="orkdoc-xref" data-doc="bonus-credits">Bonus Credits</a>).</li>' +
                '<li><strong>Class level</strong> &mdash; Your level in a class, from 1st to 6th, based on how many credits you have in it.</li>' +
                '<li><strong>Paragon</strong> &mdash; An award for a player who consistently models their class; it is granted by officers, not automatic. A Paragon can take an <strong>Apprentice</strong>.</li>' +
                '</ul>' +
                '<h3>Awards and Honors</h3>' +
                '<ul>' +
                '<li><strong>Award</strong> &mdash; Recognition given by a monarchy, recorded permanently on your profile (see <a href="#help/understanding-awards" class="orkdoc-xref" data-doc="understanding-awards">Understanding Awards</a>).</li>' +
                '<li><strong>Order / ladder award</strong> &mdash; An award that you can earn at ranks 1 through 10, such as the Order of the Rose. Ranks must be earned in order.</li>' +
                '<li><strong>Masterhood</strong> &mdash; A title recognizing deep expertise, which a monarchy may bestow after rank 10 of the matching ladder.</li>' +
                '<li><strong>Knighthood</strong> &mdash; A title that follows a masterhood in the matching area. There are five orders of Knighthood.</li>' +
                '<li><strong>Title</strong> &mdash; An award that carries nobility or special status, shown prominently on your profile.</li>' +
                '<li><strong>Peerage</strong> &mdash; The ranks of nobility among titles, such as Lord/Lady, Baron/Baroness, Duke/Duchess, and the Knighthoods.</li>' +
                '<li><strong>Beltline (peers and associates)</strong> &mdash; Who took whom. Your <strong>peer</strong> is the person who took you as their Squire, Person-at-Arms (also Man-at-Arms or Woman-at-Arms), Page or Apprentice; your <strong>associates</strong> are the people you took (see <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>).</li>' +
                '<li><strong>Recommendation (rec)</strong> &mdash; A suggestion that a player receive an award. Any logged-in player can send one (see <a href="#help/award-recommendations" class="orkdoc-xref" data-doc="award-recommendations">Award Recommendations</a>).</li>' +
                '<li><strong>Court</strong> &mdash; The gathering at which awards are presented. Officers can plan one ahead of time (see <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>).</li>' +
                '<li><strong>Scroll</strong> &mdash; A printed certificate for an award (see <a href="#help/scrollery" class="orkdoc-xref" data-doc="scrollery">The Scrollery</a>).</li>' +
                '</ul>' +
                '<h3>Using the ORK</h3>' +
                '<ul>' +
                '<li><strong>Corpora</strong> &mdash; A kingdom&rsquo;s governing document. The ORK&rsquo;s <strong>Corpora Qualified</strong> flag shows that a player has passed the Corpora test, and <strong>Reeve Qualified</strong> shows they have passed the rules test (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</li>' +
                '<li><strong>RSVP</strong> &mdash; Telling an event that you plan to attend (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>).</li>' +
                '<li><strong>What&rsquo;s New</strong> &mdash; The window that appears the first time you log in after an update, listing the highlights. The full release notes open from the version number in the footer (see <a href="#help/welcome" class="orkdoc-xref" data-doc="welcome">Welcome to the ORK</a>).</li>' +
                '<li><strong>Sign in with Amtgard</strong> &mdash; A login option that uses your Amtgard Sign-In account instead of an ORK username and password (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>).</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Can&rsquo;t find a word? Ask your park&rsquo;s officers; they will know what your kingdom means by it.</blockquote>'
            },
            {
              id: 'logging-in',
              title: 'Logging In',
              audience: 'player',
              related: ['forgot-password', 'editing-profile', 'navigation', 'glossary'],
              body: '<h2>Logging In</h2>' +
                '<p>To access your ORK account, you have two ways to sign in. Most people only ever need the first one (a username and password).</p>' +
                '<h3>Your First Login</h3>' +
                '<p>There is no sign-up button on the login page. When you start at a park, a park officer (usually the <strong>PM</strong>, the Prime Minister who keeps the records) either creates your account for you, or shows you a <strong>Self-Registration QR code</strong>: a one-time code that opens a short form on your phone where you create your own record. See below, <strong>Don&rsquo;t Have an Account?</strong>. If you have never logged in, it is normal not to have a username or password yet. Here is what to do:</p>' +
                '<ol>' +
                '<li><strong>Ask your PM or another park officer for your username.</strong> It is set when the account is created and is usually different from your persona. Officers who can edit your record can look it up in your account details.</li>' +
                '<li><strong>Ask them to confirm three things on your record:</strong> your persona is spelled the way you want it (once you can log in you can also fix it yourself with the pencil on the Player Details card), your username, and that your email address is correct. You can find your own record with the search bar (see <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a>).</li>' +
                '<li><strong>If you do not have a password,</strong> ask the officer to use <strong>Reset with QR code</strong> on your profile. You scan the code with your phone and choose your own password (and, if you wish, a new username and email) on the page that opens. See <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>.</li>' +
                '<li><strong>Log in</strong> with the steps below. After a successful login you land on your own profile.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Wondering whether you already have an account? Search for your persona. If a profile comes up, an account record exists, so ask an officer for the username rather than creating a second one. Having a record is not the same as being able to log in: a record can exist without a password you know. Your profile cannot tell you whether a password was ever set. If you are not sure, ask for the QR reset above; it works either way.</blockquote>' +
                '<h3>Username and Password</h3>' +
                '<ol>' +
                '<li><strong>Username</strong> &mdash; On the login page, enter your username. It was set when your account was created and is typically different from your persona name.</li>' +
                '<li><strong>Password</strong> &mdash; Enter your password.</li>' +
                '<li><strong>Sign In</strong> &mdash; Click the button to log in.</li>' +
                '</ol>' +
                '<p>Capital letters do not matter in your <strong>Username</strong>, but your password must be typed exactly as you set it. On a phone, watch for autocorrect or a stray space; if the page says <strong>Login failed</strong>, retype both fields slowly before assuming the account is broken.</p>' +
                '<p>After you sign in, the ORK sends you back to the page you were trying to reach, or to your own profile if you came straight to the login page. If you see <em>&ldquo;You&rsquo;ve been signed out on this device. Please log in again.&rdquo;</em>, your session on that device ended (see <strong>Signing In on More Than One Device</strong> below), and signing in again fixes it.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Suspended accounts and accounts in the penalty box cannot sign in; the page shows <em>&ldquo;Your access to the ORK has been restricted.&rdquo;</em> Records marked as a Legend (In Memoriam) are closed to login too. Ask your kingdom officers if you think this is a mistake. See the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a> for words you do not recognize.</blockquote>' +
                '<h3>Sign in with Amtgard (Optional)</h3>' +
                '<p><strong>You do not need this.</strong> It is not a second ORK account. It is an optional shortcut that lets you use an Amtgard Sign-In account (a separate Amtgard identity service) to open your existing ORK record. Your ORK username and password keep working either way. Linking needs a working email on your ORK record, so it cannot get you around a dead email address. The Amtgard Sign-In service is separate from the ORK and is run by Amtgard (the ORK&rsquo;s default setting points to idp.amtgard.com). The ORK has no sign-up page for it, and how to create an account there is decided by that service, so this help cannot describe it. For a dead email, see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>. Set up your normal login first, and come back to this section only if you want the shortcut.</p>' +
                '<p>If your account is linked to the Amtgard identity service, you can click the <strong>Sign in with Amtgard</strong> button instead. This takes you to the Amtgard authentication page, where you log in once and are returned to the ORK automatically. If your Amtgard Sign-In is not linked to an ORK record yet, the ORK shows an error on the login page; use your username and password instead, or link the accounts as described below.</p>' +
                '<h3>Linking Your ORK Record to Amtgard Sign-In</h3>' +
                '<p>To connect an ORK player record to your Amtgard Sign-In account:</p>' +
                '<ol>' +
                '<li><strong>Request a code</strong> &mdash; Start from your profile on the Amtgard Sign-In site and ask it to email you a code.</li>' +
                '<li><strong>Your Amtgard verification code</strong> &mdash; The ORK sends an email with this title to the address on your ORK account.</li>' +
                '<li><strong>Enter the code</strong> &mdash; Type it back into your Amtgard Sign-In profile, in all capital letters, to finish linking.</li>' +
                '</ol>' +
                '<ul>' +
                '<li>The code expires after <strong>10 minutes</strong>. If it runs out, request a new one.</li>' +
                '<li>The code only goes to the email address on your ORK account, so keep that address current (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>).</li>' +
                '<li>Once the link is made, sign in again with <strong>Sign in with Amtgard</strong> to start a fresh session.</li>' +
                '</ul>' +
                '<h3>Signing In on More Than One Device</h3>' +
                '<p>You can stay signed in on up to <strong>six devices or apps</strong> at once. Signing in on your phone does not sign you out on your laptop. If you sign in on a seventh, the ORK makes room by signing out the session you used least recently.</p>' +
                '<h3>Log Out and Log Out Everywhere</h3>' +
                '<p>Click your persona name in the top-right corner of the nav bar to open your account menu:</p>' +
                '<ul>' +
                '<li><strong>Log Out</strong> signs out only the browser you are using.</li>' +
                '<li><strong>Log Out Everywhere</strong> appears only when you are signed in on more than one device. It opens a window listing every active session: the browser or app and device (for example, &ldquo;Chrome on Android&rdquo;), its internet address, and when it was last used. Your current session is marked <strong>(this one)</strong>. Click <strong>Log Out All</strong> to sign out of every session, or <strong>Cancel</strong> to keep them.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you used a shared or public computer and forgot to log out, sign in on your own device and use <strong>Log Out Everywhere</strong>. It is also a good way to check whether anything on the list looks unfamiliar.</blockquote>' +
                '<h3>Password Expiration</h3>' +
                '<p>For security, ORK passwords expire every <strong>2 years</strong>. When your password expires:</p>' +
                '<ul>' +
                '<li>You will not be able to log in until you change it</li>' +
                '<li>If you are already viewing your profile, you will see a warning banner alerting you that your password has expired or is expiring soon</li>' +
                '<li>Use the <strong>Forgot your password?</strong> link on the login page to receive a temporary password by email, then log in and set a new one</li>' +
                '</ul>' +
                '<p>If you have been away for years, assume your old password has expired. An expired password can only be replaced through the reset email or the officer&rsquo;s QR code. If the email on your record is dead or you have forgotten your username, skip the email and go straight to the officer&rsquo;s QR code (see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>). A new password set that way is good for another 2 years.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your profile page shows when your password expires under the <strong>Player Details</strong> card. If it is within two weeks, you will see a yellow warning.</blockquote>' +
                '<h3>Can\'t Get Into Your Account?</h3>' +
                '<p>If there is no email on your account, or you cannot remember your username, the <strong>Forgot your password?</strong> email cannot help you. Instead, ask an officer at your park to reset your account in person. They can show you a QR code from your player profile; scanning it with your phone lets you set a new password, change your username, and add an email address. See <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a> for the full steps.</p>' +
                '<h3>Don\'t Have an Account?</h3>' +
                '<p>You cannot create an account from the login page, and no one can sign up from outside the ORK. Your park officers set you up when you start participating, in one of two ways: they add you themselves, or they show you a <strong>Self-Registration QR code</strong>. That code is created by an officer, or by the staff at an event&rsquo;s gate, works for one new player and expires after 15 minutes. You scan it with your phone, fill in your persona, email, username and a password (plus an optional &ldquo;How did you find us?&rdquo; question), and your own account is created. Either way an officer or event staff member is involved. See <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a> and <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a> for the officer side. Already played before? Do not self-register: see <strong>Returning After Years</strong> in <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>.</p>' +
                '<h3>Getting Help When Nothing Works</h3>' +
                '<p>Work up the chain, closest first:</p>' +
                '<ol>' +
                '<li><strong>Your park officers</strong> (Monarch, Regent, Prime Minister). They can reset your login in person with a QR code.</li>' +
                '<li><strong>Your kingdom officers.</strong> If your park has no officer who can reach you, kingdom officers can do the same.</li>' +
                '<li><strong>The ORK administrators.</strong> They handle what officers cannot, such as a locked-out account that no officer can reach in person. Reach them through the ORK Discord server. Once you are logged in, the <strong>Amtgard ORK Discord</strong> link is in the <strong>Resources</strong> menu (the book icon in the top bar; this is the one menu name used everywhere in this help). If you cannot log in, the invite is <a href="https://discord.gg/YTS82nxnsh" target="_blank" rel="noopener noreferrer">https://discord.gg/YTS82nxnsh</a>, and the <strong>Ask on the Amtgard ORK Discord</strong> button at the bottom of this help window opens the same server. Join, then ask in the help and troubleshooting channel. You can also ask a friend or a park officer to send you the invite.</li>' +
                '</ol>' +
                '<p>Whoever you ask, give them your <strong>persona</strong>, your <strong>park and kingdom</strong>, and <strong>what you see</strong> (for example, the exact message on the login page). Do not post legal names, email addresses or anything about a minor in a public channel; offer to share them privately. The administrators&rsquo; own guide is <a href="#help/admin-guide" class="orkdoc-xref" data-doc="admin-guide">ORK Administrator Guide</a>.</p>' +
                '<h3>Minors and Families</h3>' +
                '<p>A younger player has the same kind of account as anyone else, and the ORK has no age or guardian field. A parent can ask the park officers to create the account and sit with the child for the first login. For what other people can see, follow the <em>Privacy Checklist</em> in <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>. See also <a href="#help/welcome" class="orkdoc-xref" data-doc="welcome">Welcome to the ORK</a> and <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a> for the policy side.</p>'
            },
            {
              id: 'forgot-password',
              title: 'Forgot Your Password',
              audience: 'player',
              related: ['logging-in', 'editing-profile', 'player-admin', 'player-merge', 'search', 'glossary'],
              body: '<h2>Forgot Your Password</h2>' +
                '<p>If you cannot remember your password or it has expired, you can request a reset from the login page.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Start here if you have never logged in, or you have lost your username or email:</strong> the email reset below will not work for you, and that is completely normal. Go straight to the section <strong>No Email on File, or Forgot Your Username?</strong> further down this page: an officer at your park shows a QR code, you scan it with your phone, and you set everything yourself on the spot.</blockquote>' +
                '<h3>How to Reset Your Password</h3>' +
                '<ol>' +
                '<li>From the login page, click the <strong>Forgot your password?</strong> link</li>' +
                '<li>Enter your <strong>Username</strong> and the <strong>Email address</strong> associated with your account</li>' +
                '<li>Click <strong>Send Reset Email</strong></li>' +
                '<li>Check your email for a message from the ORK with a temporary password</li>' +
                '<li>Use the temporary password to log in, then immediately change your password: open your profile, click the pencil on <strong>Player Details</strong>, and enter a <strong>New Password</strong> and <strong>Confirm Password</strong> in the <strong>Update Account</strong> window</li>' +
                '</ol>' +
                '<p>Do this on whatever device is easiest. On a phone, tap the <strong>Forgot your password?</strong> link under the <strong>Sign In</strong> button, and keep your email app handy.</p>' +
                '<h3>Important Details</h3>' +
                '<ul>' +
                '<li>The temporary password is valid for <strong>24 hours</strong> only &mdash; if you do not use it in time, you will need to request another one</li>' +
                '<li>You must provide both your username and email &mdash; they must match what is on file for your account. If they do not, the page shows an error under the form instead of sending anything.</li>' +
                '<li>If the email does not arrive, check your spam or junk folder, and make sure you typed the same address that is on your profile (not an older one).</li>' +
                '<li>After logging in with the temporary password, change it right away by editing your profile (click the pencil icon on <strong>Player Details</strong>)</li>' +
                '</ul>' +
                '<h3>No Email on File, or Forgot Your Username?</h3>' +
                '<p>The reset email only works if your username and email match what is on file. If they don\'t, any officer at your park can reset your account <strong>in person</strong> with a QR code:</p>' +
                '<ol>' +
                '<li>The officer opens your player profile. In the <strong>Player Details</strong> card, under <strong>Can\'t log in?</strong>, they click <strong>Reset with QR code</strong>. (The same tool is the <strong>Account Helper</strong> button in the Update Account window.)</li>' +
                '<li>Scan the QR code with your phone. It opens an <strong>Account Recovery</strong> page that names the account it belongs to. If that isn\'t you, tell the officer.</li>' +
                '<li>Enter a new password twice. You can also change your username here.</li>' +
                '<li>Enter an email address. One is required, so the regular reset email can reach you next time.</li>' +
                '<li>Save. You are signed in on that phone right away, and any other sessions on your account are signed out.</li>' +
                '</ol>' +
                '<ul>' +
                '<li>Each code works once and expires after <strong>15 minutes</strong>. The recovery page shows how much time is left.</li>' +
                '<li>If the code expires, or the officer clicks <strong>Generate new code</strong>, the old code stops working. Ask the officer for a new one.</li>' +
                '<li>A recovery code does not lift a suspension. If your account is suspended, your new password is saved but you are not signed in.</li>' +
                '</ul>' +
                '<h3>Returning After Years: Which Record Do I Use?</h3>' +
                '<p>If you played years ago and your old email is dead, you want to get back into your <strong>old</strong> record, with its credits and awards, and not start fresh. A new record made for you at your park splits your history across two profiles. Recommended order:</p>' +
                '<ol>' +
                '<li><strong>Find the old record.</strong> Use the <strong>Search Players</strong> page, which includes inactive players, and try old spellings of your persona and your old kingdom (see <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a>). Open it and check the awards and attendance are yours.</li>' +
                '<li><strong>Tell your officer which record is the real one.</strong> Every step below is done on the old record, not the new one.</li>' +
                '<li><strong>If the old record is in another park, move it home.</strong> Players cannot move themselves. An officer with Create access at your old park or your new park (or a kingdom officer above either) uses <strong>Move Player</strong> to bring the old record to your home park (see <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a>). No ORK administrator is needed, and the awards and attendance stay put.</li>' +
                '<li><strong>Reset the old record with a QR code.</strong> An officer who has edit authority over the record where it now sits (after the move, your new park&rsquo;s officers) opens the old record and uses <strong>Reset with QR code</strong>. You scan it and set your password, username, and a current email. If you cannot get the move done first, an officer from your old park or kingdom can make the QR code instead.</li>' +
                '<li><strong>Merge the new duplicate into the old one.</strong> Now both records are in the same park, so a park officer can do it with Merge Players, choosing the old record as <strong>Player to Keep</strong>. The new record is deleted and its attendance moves across (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>). The kept record keeps its own login, so the QR reset and the merge can be done in either order, as long as the old record is the one kept.</li>' +
                '</ol>' +
                '<h3>What to Tell Your PM</h3>' +
                '<p>Your PM (Prime Minister) may never have done this, so hand them a short note. Words used above, in plain terms: <strong>Move Player</strong> is an officer tool that changes which park a record belongs to; <strong>Create access</strong> is the permission level the Monarch, Regent and Prime Minister of a park or kingdom all hold; <strong>edit authority</strong> means being an officer who is allowed to edit that player&rsquo;s record; <strong>Player to Keep</strong> is the record you pick in the merge tool to survive, the old one. A PM without Create access cannot do the move; any of the three officers above can, or a kingdom officer.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Copy and send:</strong> &ldquo;I played before. My old persona is ____, my old park was ____ in ____. I have found the old record. Please, in this order: (1) Move Player to bring the old record to our park, (2) Reset with QR code on the old record so I can set a password and email, (3) Merge Players with the old record as Player to Keep, so my new record folds into it. I will be there in person.&rdquo;</blockquote>' +
                '<p>Officers: this page is written for players. The full steps for you are in <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a> (officer article) and <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a> (officer article). Please read both before you start, and use the QR identity check described below.</p>' +
                '<p><strong>When you need an ORK administrator:</strong> only if the move cannot be done by an officer, or if both records must stay where they are in two different kingdoms, because merging across kingdoms is admin-only. In that case ask in the ORK Discord help channel (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>) with both personas and parks and which record to keep.</p>' +
                '<h3>How Does an Officer Know It Is Really You?</h3>' +
                '<p>The ORK does not check this for the officer, and it has no rule about what proof to ask for. The QR code logs whoever scans it into that account, so the officer has to be sure first. Sensible things to confirm, in person where possible, are the persona and the old home park, your legal name, and what you can tell them about your history (awards, old officers, who you played with). An officer who knows you from the old days is the best proof of all. Your kingdom may have its own rules about this, so follow them.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Officers: never make a QR code for a record unless you are standing with the person and are satisfied it is theirs. Whoever scans it gets full control of that account, and the old password stops working.</blockquote>' +
                '<h3>What Happens to the Email on the Record?</h3>' +
                '<p>The email you type on the recovery page <strong>replaces</strong> the one on the record. The old address is no longer used for password resets or Amtgard Sign-In codes. The same page also sets your new password, which is good for 2 years.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Only officers who can already edit your player record can create a recovery code, and they cannot create one for their own account.</blockquote>'
            },
            {
              id: 'navigation',
              title: 'Navigating the ORK',
              audience: 'player',
              related: ['search', 'logging-in', 'dark-mode', 'glossary'],
              body: '<h2>Navigating the ORK</h2>' +
                '<p>The ORK navigation bar is pinned to the <strong>top</strong> of every page, so it stays in view as you scroll. It gives you quick access to search, your home kingdom and park, help, the theme button, and your account menu. Pages mention words like <em>kingdom</em>, <em>park</em>, and <em>principality</em>; if any are new to you, see the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>.</p>' +
                '<h3>Breadcrumb Navigation (Left Side)</h3>' +
                '<p>On the left side of the nav bar, you will see breadcrumb links showing where you are &mdash; for example, <strong>Kingdom &raquo; Park &raquo; Player</strong>. Click any breadcrumb to jump back to that page. On mobile, tap the home icon to return to the front page.</p>' +
                '<h3>Search</h3>' +
                '<p>Click the <strong>magnifying glass</strong> icon to open the universal search bar. Start typing to search across players, parks, kingdoms, and companies/households. See the <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a> article for more details.</p>' +
                '<h3>Home Kingdom &amp; Park Links</h3>' +
                '<p>When you are logged in, you will see quick-link buttons for your home <strong>kingdom</strong> (chess rook icon) and home <strong>park</strong> (tree icon). Click either one to jump directly to that page. If your park belongs to a principality, the buttons show your <strong>principality</strong> as well as its parent kingdom.</p>' +
                '<h3>Theme Button</h3>' +
                '<p>The small round button next to the Resources menu switches between light, dark, and automatic themes. It works whether or not you are logged in. See <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">Dark Mode</a>.</p>' +
                '<h3>Resources Menu</h3>' +
                '<p>Click the <strong>book</strong> icon to open the Resources dropdown, which contains:</p>' +
                '<ul>' +
                '<li><strong>Amtgard Website</strong> &mdash; The official amtgard.com site</li>' +
                '<li><strong>Amtgard Wiki</strong> &mdash; Community wiki with rules, history, and more</li>' +
                '<li><strong>Amtgard ORK Discord</strong> &mdash; Join the community Discord server (shown when you are logged in)</li>' +
                '<li><strong>Find a Chapter</strong> &mdash; Interactive map at play.amtgard.com</li>' +
                '<li><strong>ORK Documentation</strong> &mdash; Opens this help system</li>' +
                '</ul>' +
                '<h3>Maintenance &amp; Connection Notices</h3>' +
                '<p>From time to time you may see a <strong>Scheduled Maintenance</strong> notice in the nav bar. Click it to see when the ORK will be briefly unavailable and why. If your device loses its internet connection, an <strong>offline banner</strong> appears at the bottom of the page to let you know &mdash; changes may not save until your connection is restored.</p>' +
                '<h3>Your Profile Menu</h3>' +
                '<p>When logged in, your persona name and avatar appear on the far right. Click to open a dropdown with:</p>' +
                '<ul>' +
                '<li><strong>View Profile</strong> &mdash; Go to your player profile page. A <strong>red dot</strong> on your avatar, and a number beside this link, mean something is waiting on your My Amtgard tab: a beltline request to answer (see <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>) or an unread notification</li>' +
                '<li><strong>ORK Admin</strong> &mdash; Access the admin panel (only visible if you have officer or admin permissions; if you do not see it, you do not need it)</li>' +
                '<li><strong>Log Out</strong> &mdash; Sign out of this browser</li>' +
                '<li><strong>Log Out Everywhere</strong> &mdash; Sign out of every device at once (only shown when you are signed in on more than one device; see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>)</li>' +
                '</ul>' +
                '<p>If you are not logged in, you will see a <strong>Login</strong> button instead. Officer tools (managing your park or kingdom) are on your park and kingdom pages, not in this menu; see <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>.</p>' +
                '<h3>On a Phone</h3>' +
                '<p>On a narrow screen the bar tightens: a <strong>home icon</strong> takes you back to the front page, the search box shortens its hint to <strong>Search&hellip;</strong>, and the Scheduled Maintenance notice becomes a bar you can tap for details.</p>' +
                '<h3>Release Notes</h3>' +
                '<p>The navigation bar described above is at the <strong>top</strong> of the page, with your persona name at its top-right corner. Only the version number lives at the <strong>bottom</strong>, in the footer. The footer at the bottom of every page shows the current ORK version number. Click it to open the <strong>ORK Release Notes</strong>, which list what changed in each release.</p>'
            },
            {
              id: 'search',
              title: 'Using Search',
              audience: 'player',
              related: ['navigation', 'working-with-tables', 'viewing-profile', 'logging-in', 'forgot-password', 'glossary'],
              body: '<h2>Using Search</h2>' +
                '<p>The ORK has a universal search built into the navigation bar that lets you quickly find players, parks, kingdoms, and companies or households.</p>' +
                '<h3>How to Search</h3>' +
                '<ol>' +
                '<li>Click the <strong>magnifying glass</strong> icon in the nav bar</li>' +
                '<li>Type at least <strong>2 characters</strong> into the search field</li>' +
                '<li>Results appear automatically in a dropdown, grouped by category: <strong>Players</strong>, <strong>Parks</strong>, <strong>Kingdoms</strong>, and <strong>Companies &amp; Households</strong></li>' +
                '<li>Click any result to go to that page</li>' +
                '</ol>' +
                '<p>The quick search is meant for a fast jump, so it shows only the first few matches in each group and looks at <strong>active</strong> players and parks. You can search by persona name. Players marked as a <strong>Legend</strong> (In Memoriam) show a Legend tag next to the name. If you see <strong>No results found</strong>, try fewer letters or a different spelling, or use the full player search below. Anyone can use search without logging in.</p>' +
                '<h3>Find Yourself</h3>' +
                '<p>Want to check that your own record exists and your persona is spelled correctly? You do not need to be logged in.</p>' +
                '<ol>' +
                '<li>Click the magnifying glass in the top bar (on a phone it is in the same bar) and type your persona, or part of it.</li>' +
                '<li>Under <strong>Players</strong>, find your name. The line under it shows the kingdom abbreviation and park, so you can tell it is you.</li>' +
                '<li>Click it to open your profile and check the spelling.</li>' +
                '</ol>' +
                '<p><strong>Not found?</strong> The quick search only shows active players, so try the <strong>Search Players</strong> page below, which also lists inactive players. Try fewer letters, another spelling, or an old persona. <strong>Spelled wrong?</strong> If you can log in, fix it yourself with the pencil on the Player Details card (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>). If you cannot log in, ask a park officer to correct it or to do the QR reset (see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>). <strong>Not there at all?</strong> Ask your PM to create your record; do not ask for a second one if you played before.</p>' +
                '<h3>What Search Matches</h3>' +
                '<ul>' +
                '<li><strong>Quick search</strong> (the top bar) looks for persona names.</li>' +
                '<li><strong>The Search Players page</strong> also matches usernames and other names on the record, and a player&rsquo;s legal first and last name, <em>except</em> for players who have turned on <strong>Restrict Mundane Name Visibility</strong>, whose legal name cannot be found by searching (ORK Administrators excepted). Searching for a child&rsquo;s legal name therefore only works if their record does not hide it. The page works without logging in, so a stranger who knows a legal name could find that player&rsquo;s persona. To prevent that, see the <em>Privacy Checklist</em> in <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>.</li>' +
                '</ul>' +
                '<h3>Search Priority</h3>' +
                '<p>Results from your home kingdom and park are prioritized and appear first. This makes it faster to find people in your local community.</p>' +
                '<h3>Prefix Scoping</h3>' +
                '<p>You can narrow your search to a specific kingdom or park using abbreviation prefixes:</p>' +
                '<ul>' +
                '<li><strong>KD: search term</strong> &mdash; Replace "KD" with a kingdom abbreviation (e.g., <strong>GE: Aragon</strong>) to search only within that kingdom</li>' +
                '<li><strong>KD:PK search term</strong> &mdash; Add a park abbreviation after the kingdom (e.g., <strong>GE:CL Aragon</strong>) to search within a specific park of that kingdom</li>' +
                '</ul>' +
                '<p>Type a <strong>space</strong> after the prefix, then the name. If the abbreviation is not recognized, the search runs across everything instead. A player result shows their kingdom abbreviation and park under their name, which is a handy way to learn them.</p>' +
                '<h3>Full Player Search Page</h3>' +
                '<p>Like the quick search, this page works without logging in, so you can use it to look for your old record when you cannot get into your account. For a more thorough search that includes inactive players, go to the <strong>Search Players</strong> link on the home page under Reports and Utilities. This opens a dedicated search page with results displayed in a table showing kingdom, park, and player name. Results include both active and inactive players, with inactive and banned players clearly marked. The kingdom and park pages each have their own <strong>Search Players</strong> link that searches only within that kingdom or park. Type at least 2 characters in the <strong>Player</strong> box. The table hides the Kingdom column on a phone.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> You can use the keyboard to navigate search results. Press <strong>Arrow Down</strong> to move into the results, <strong>Arrow Up</strong> to move back, and <strong>Escape</strong> to close the dropdown.</blockquote>'
            },
            {
              id: 'working-with-tables',
              title: 'Working with Tables',
              audience: 'player',
              since: '3.5.5',
              related: ['profile-sections', 'recommendations-manager', 'reports-overview'],
              body: '<h2>Working with Tables</h2>' +
                '<p>Most lists on kingdom, park, and player pages share the same table toolbar, so once you learn one table you know them all.</p>' +
                '<p>The toolbar sits <strong>just above the table</strong>: the <strong>Show</strong> menu is on the left, and the <strong>Search...</strong> box is on the right. The column headers are the first row of the table itself. Anyone can use these tools, including people who are not logged in, on any table that has them (there is nothing to turn on).</p>' +
                '<h3>The Table Toolbar</h3>' +
                '<ul>' +
                '<li><strong>Sort</strong> &mdash; Click any column header to sort by that column. Click it again to reverse the order. Action columns (buttons such as edit or delete) do not sort.</li>' +
                '<li><strong>Show</strong> &mdash; Choose how many rows appear per page: 10, 25, 50, 100, or All. Most tables start at 25.</li>' +
                '<li><strong>Search&hellip;</strong> &mdash; Type in the search box to filter the table instantly. It matches text in any column.</li>' +
                '<li><strong>Pages</strong> &mdash; Below the table, a line shows which rows you are seeing out of the total, with page buttons to move through the rest.</li>' +
                '<li><strong>Export CSV</strong> (or <strong>CSV</strong>) &mdash; Downloads the table as a spreadsheet file you can open in Excel, Google Sheets, or Numbers.</li>' +
                '</ul>' +
                '<p>The export matches what you are looking at: your search and sort are applied, but it includes <strong>every matching row</strong>, not only the current page. Button columns are left out.</p>' +
                '<h3>Where You\'ll Find It</h3>' +
                '<ul>' +
                '<li><strong>Kingdom pages</strong> &mdash; The Parks list (in list view) and each principality\'s parks table on the Parks tab; the Recommendations table; and <strong>Show Granted &amp; Dismissed Recommendations</strong>.</li>' +
                '<li><strong>Park pages</strong> &mdash; The Recommendations table and the granted and dismissed recommendations list.</li>' +
                '<li><strong>Player profiles</strong> &mdash; The Awards, Titles, Attendance, Class Levels, Bonus Credits, Recommendations, and Notes tables, plus revoked awards and titles where they appear.</li>' +
                '</ul>' +
                '<p>The Recommendations tables on kingdom and park pages also keep their own <strong>Print</strong> and <strong>CSV</strong> buttons in the filter bar above the table.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> On a phone, wide tables scroll sideways. Swipe left on the table to see the remaining columns.</blockquote>' +
                '<h3>On a Phone</h3>' +
                '<p>You can search a roster or any other table on your phone. The toolbar uses the same <strong>Show</strong> and <strong>Search...</strong> controls, and when the screen is too narrow for them to sit side by side they wrap onto a second line. Tap the search box, type, and the rows filter as you go. Tap a column header to sort. A few columns (for example <strong>Kingdom</strong> on the player search page) are hidden on a narrow screen to save room, and the table scrolls sideways for the rest. Officer articles that mention lists and reports (for example <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>, <a href="#help/reports-overview" class="orkdoc-xref" data-doc="reports-overview">Reports Overview</a> and <a href="#help/recommendations-manager" class="orkdoc-xref" data-doc="recommendations-manager">Recommendations Manager</a>) use these same tools. Dark mode applies to table toolbars too (see <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">Dark Mode</a>).</p>'
            }
          ]
        },
        {
          id: 'viewer-preferences',
          title: 'Display & Viewer Preferences',
          icon: 'fas fa-sliders-h',
          articles: [
            {
              id: 'dark-mode',
              title: 'Dark Mode',
              audience: 'player',
              related: ['accessibility-fonts', 'design-my-profile', 'about-and-milestones', 'navigation'],
              body: '<h2>Dark Mode</h2>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> On a phone, <strong>Auto</strong> follows the dark or light setting of your phone itself, so you can change the whole look from your phone&rsquo;s display settings without touching the ORK.</blockquote>' +
                '<p>The ORK can be viewed in a bright <strong>light</strong> theme, a low-light <strong>dark</strong> theme, or an <strong>auto</strong> mode that simply follows whatever your device is already set to. Dark mode is easier on the eyes in dim rooms and at night, and it can save battery on some screens.</p>' +
                '<h3>Where to find it</h3>' +
                '<p>Look for the small round theme button in the top navigation bar &mdash; it shows a sun, a moon, or a half-filled circle depending on the mode you\'re in. You don\'t need to be logged in to use it.</p>' +
                '<h3>The three modes</h3>' +
                '<p>Each click of the button moves you to the next mode in a simple loop:</p>' +
                '<ul>' +
                '<li><strong>Auto (half circle):</strong> The ORK matches your device\'s own light-or-dark setting. If your phone or computer switches to dark in the evening, the ORK follows along automatically. This is the starting mode until you pick something else.</li>' +
                '<li><strong>Dark (moon):</strong> Always shows the dark theme, no matter what your device is set to.</li>' +
                '<li><strong>Light (sun):</strong> Always shows the bright theme.</li>' +
                '</ul>' +
                '<p>So the cycle is <strong>Auto &raquo; Dark &raquo; Light &raquo; Auto</strong>. Just keep clicking until you reach the look you want. Hover over the button to see a label confirming the current mode.</p>' +
                '<h3>Does my choice stick?</h3>' +
                '<p>Yes. Once you pick Dark or Light, the ORK remembers it in your browser and keeps using it on this device every time you come back. Choosing Auto clears that saved choice and hands control back to your device\'s setting.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Your theme choice is saved per browser and device, not to your account. If you use the ORK on your phone and your laptop, you can set each one independently &mdash; and you may need to pick your preference again on a new device or after clearing your browser data. If your browser blocks site storage (some private-browsing modes do), the ORK cannot remember your choice and it may reset the next time you visit.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Leaving it on Auto is the most hands-off option &mdash; the ORK will quietly switch to dark in the evening and back to light in the morning if your device does the same.</blockquote>'
            },
            {
              id: 'accessibility-fonts',
              title: 'Accessibility & Font Preferences',
              audience: 'player',
              related: ['dark-mode', 'profile-name-and-colors', 'editing-profile', 'glossary'],
              body: '<h2>Accessibility &amp; Font Preferences</h2>' +
                '<p>The ORK lets you adjust the typefaces used across the site to make text easier to read. These settings live on <strong>your own profile</strong>, so they travel with your account wherever you sign in.</p>' +
                '<h3>The default font</h3>' +
                '<p>Out of the box, the ORK uses <strong>Open Sans</strong> &mdash; a clean, modern, highly legible typeface chosen specifically because it reads well on screens of every size. Most people won\'t need to change anything; the two preferences below are there if you\'d like a different reading experience.</p>' +
                '<h3>Where to find these settings</h3>' +
                '<ol>' +
                '<li><strong>Player Details</strong> &mdash; Open your own player profile, find this card, and click the pencil (edit) button.</li>' +
                '<li><strong>Preferences</strong> &mdash; In the window that opens, scroll to this section. There you\'ll find two checkboxes for fonts.</li>' +
                '<li><strong>Tick and save</strong> &mdash; Tick the one you want and save. The change applies across the whole site for your account.</li>' +
                '<li><strong>Can\'t find it?</strong> You need to be signed in. The pencil is on <em>your own</em> profile (and on other players\' profiles only for officers who can edit them), so these settings only change how <em>you</em> see the site.</li>' +
                '</ol>' +
                '<h3>Basic Fonts</h3>' +
                '<p>Some corners of the ORK allow decorative or stylized lettering &mdash; for example, a fancy font for a persona name on a profile header. Turning on <strong>Basic Fonts</strong> overrides those flourishes and shows everything in plain, standard type instead. Choose this if stylistic fonts are hard for you to read or you simply prefer a consistent, no-frills look.</p>' +
                '<h3>Use Dyslexia-friendly Fonts</h3>' +
                '<p>Turning on <strong>Use Dyslexia-friendly Fonts</strong> switches the entire site to <strong>Lexend</strong>, a typeface designed to improve reading proficiency for people with reading difficulties such as dyslexia. Like Basic Fonts, it applies everywhere for your account and replaces any decorative fonts.</p>' +
                '<h3>How these interact with custom name fonts</h3>' +
                '<p>If you\'ve picked a decorative font for your persona name (see <a href="#help/profile-name-and-colors" class="orkdoc-xref" data-doc="profile-name-and-colors">Your Display Name &amp; Name Font</a>), keep in mind that turning on <strong>either</strong> Basic Fonts or Dyslexia-friendly Fonts will hide that custom font when <em>you</em> are viewing pages &mdash; readability comes first. Other people who haven\'t enabled those preferences will still see your chosen name font normally.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> These font preferences are tied to your account, so they follow you to any device where you log in &mdash; unlike <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">Dark Mode</a>, which is saved per browser.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> You can combine a font preference with Dark Mode. For example, Dyslexia-friendly Fonts plus the dark theme gives you a low-glare, high-readability view at the same time.</blockquote>'
            }
          ]
        },
        {
          id: 'player-profiles',
          title: 'Player Profiles',
          icon: 'fas fa-user',
          articles: [
            {
              id: 'viewing-profile',
              title: 'Viewing Your Profile',
              audience: 'player',
              related: ['profile-sections', 'editing-profile', 'design-my-profile', 'waivers-dues'],
              body: '<h2>Viewing Your Profile</h2>' +
                '<p>Your player profile is the central hub for your Amtgard record. To get there, click your persona name in the top-right corner of the nav bar and choose <strong>View Profile</strong>.</p>' +
                '<h3>My Amtgard Dashboard</h3>' +
                '<p>When you view your own profile, the first tab you see is <strong>My Amtgard</strong> &mdash; a personal dashboard designed to give you a quick overview of your Amtgard life.</p>' +
                '<p>The dashboard includes:</p>' +
                '<ul>' +
                '<li><strong>Alerts</strong> &mdash; Important notifications appear at the top, such as overdue dues, missing waiver status, or an expired/expiring password</li>' +
                '<li><strong>26-Week Attendance</strong> &mdash; A small bar chart of the last 26 weeks, marking the weeks you attended and the weeks you were <em>Not signed in</em></li>' +
                '<li><strong>Recent Sign-ins</strong> and <strong>Class Progress</strong> &mdash; Your latest sign-ins, plus progress bars for your three most recently played classes showing how close you are to the next level (levels 1 through 6)</li>' +
                '<li><strong>Notifications</strong> &mdash; Notices such as an award you recommended or seconded being granted, an event you RSVP\'d to being cancelled, or a beltline request you can <strong>Confirm</strong> or <strong>Decline</strong> right there</li>' +
                '<li><strong>Recent Awards</strong> and <strong>Recent Titles</strong> &mdash; Awards and titles from roughly the last 100 days, with a link to the full tab</li>' +
                '<li><strong>Current Offices</strong> &mdash; Any current officer roles you hold at your park or kingdom</li>' +
                '<li><strong>What I&rsquo;m Running</strong> &mdash; Your staff roles and the schedule items you lead at events that are not over yet. It appears only when you have some</li>' +
                '<li><strong>Upcoming Events</strong> &mdash; Events you have RSVP\'d to or hold a paid ticket for. A cancelled or postponed event is marked (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>)</li>' +
                '<li><strong>My Beltline</strong> &mdash; Your peers and associates, where you can add, confirm or end an association yourself (see <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>)</li>' +
                '<li><strong>Feast Preferences</strong> &mdash; The diet and allergen details you chose to share</li>' +
                '<li><strong>Amtgard Tenure</strong> &mdash; How many years you have been playing, counted from your earliest attendance record on the ORK, or from the <strong>Player Since</strong> date an officer has set for you</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Tenure and the other numbers are only as old as the ORK\'s data. If you played for years on paper sign-in sheets or an older system before your first ORK attendance, that time will not be counted. If your start date looks too recent, ask your Prime Minister or another park officer to set your <strong>Player Since</strong> date (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>). That corrects the date and your tenure, but not your credits.</blockquote>' +
                '<h3>Stats Row</h3>' +
                '<p>Below the profile hero, four stat cards show your total <strong>Attendance</strong>, <strong>Awards</strong>, <strong>Titles</strong>, and <strong>Last Played</strong> class. Click any of these to jump directly to that tab.</p>' +
                '<h3>Where to Find Things on Your Profile</h3>' +
                '<p>Your profile has a large header at the top (the <em>hero</em>), a row of stat cards, a column of cards down the side (the <em>sidebar</em>), and a row of tabs. On a phone the sidebar cards sit below the header and tabs, so scroll down to reach them.</p>' +
                '<ul>' +
                '<li><strong>Waiver badge</strong> &mdash; In the header, under your persona name, there is a row of small badges. One reads <strong>Waivered</strong> (blue) or <strong>Needs Waiver</strong> (yellow). Next to it is your dues badge: <strong>Dues Paid</strong>, <strong>Dues Expired</strong> or <strong>No Dues on File</strong>. An <strong>Active</strong> or <strong>Inactive</strong> badge and, for newer players, a <strong>New Player</strong> badge sit in the same row. See <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a> for what each one means.</li>' +
                '<li><strong>Dues card</strong> &mdash; In the sidebar, listing each park where your dues are still running and the date they are paid through.</li>' +
                '<li><strong>Player Details card</strong> &mdash; At the top of the sidebar: persona, pronouns, the dates you joined, your last sign-in and, for you only, your username and password expiry.</li>' +
                '<li><strong>Class Levels tab</strong> &mdash; The last tab in the row. It lists <em>every</em> class you have credits in, with credits and level for each. The My Amtgard dashboard only shows progress bars for your three most recently played classes, so use this tab (or click the <strong>Last Played</strong> stat card) to see the rest. Classes where you hold the Paragon award carry a <strong>Paragon</strong> badge.</li>' +
                '<li><strong>Running at Events</strong> &mdash; In the sidebar, when the player has upcoming event duties (on your own profile it is called <strong>What I&rsquo;m Running</strong>). It lists their staff roles and the schedule items they lead. Only logged-in players see it.</li>' +
                '<li><strong>Awards and Titles tabs</strong> &mdash; See <a href="#help/viewing-awards" class="orkdoc-xref" data-doc="viewing-awards">Viewing Your Awards</a>.</li>' +
                '</ul>' +
                '<h3>Who Can See What</h3>' +
                '<p>Amtgard profiles are public by design: a player profile can be opened by anyone with the link, even someone who is not logged in. The table shows what each kind of viewer sees. &ldquo;Home-park officer&rdquo; means an officer with edit access to the player\'s home park (park Monarch, Regent or Prime Minister, or a kingdom officer or ORK administrator above them).</p>' +
                '<ul>' +
                '<li><strong>Public to everyone:</strong> persona, pronouns, photo, heraldry, home park, awards, titles, attendance, class levels and the waiver and dues badges.</li>' +
                '<li><strong>Hidden unless the player allows it:</strong> real name and email (and then only to logged-in players).</li>' +
                '<li><strong>Never shown on the profile page:</strong> password, and the waiver scan. Only the player and their home-park officers see the username.</li>' +
                '</ul>' +
                '<table><thead><tr><th>Item</th><th>Not logged in</th><th>Any logged-in player</th><th>The player and home-park officers</th></tr></thead><tbody>' +
                '<tr><td>Persona, pronouns, photo, heraldry, home park</td><td>Yes</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td>Awards, Titles, Attendance history, Class Levels</td><td>Yes</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td>Waivered / Needs Waiver and dues badges</td><td>Yes</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td>About, Story and Milestones</td><td>Yes, if written</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td>Given Name, Surname, Email</td><td>Never</td><td>Only if the player ticked the matching box in Design My Profile <em>and</em> Restrict Mundane Name Visibility is off</td><td>Always</td></tr>' +
                '<tr><td>Username and password expiry</td><td>No</td><td>No</td><td>Yes</td></tr>' +
                '<tr><td>&ldquo;How did you find us?&rdquo; answer (in the Update Account window)</td><td>No</td><td>No</td><td>Yes</td></tr>' +
                '<tr><td>A waiver scan (see the note below)</td><td>No</td><td>No</td><td>Not on the profile page</td></tr>' +
                '<tr><td>Recommendations tab</td><td>No (a log-in prompt)</td><td>Yes, unless the kingdom keeps recommendations private; you can always see your own</td><td>Yes</td></tr>' +
                '<tr><td>Notes tab (officer notes)</td><td>No</td><td>No</td><td>Officers yes; the player only sees it if old imported notes exist</td></tr>' +
                '<tr><td>Beltline (peers and associates) and Feast Preferences on the About tab</td><td>Beltline: shown unless the player turned them off. Feast Preferences: off unless the player turned them on</td><td>Same</td><td>Same</td></tr>' +
                '</tbody></table>' +
                '<p>The awards, titles, attendance and class-level lists have no privacy switch: they are the public record of the game. If you are worried about what a profile shows, the things you can change are the photo (leave it blank or remove it), the real name and email (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>), Associates and Feast Preferences (see <a href="#help/profile-sections" class="orkdoc-xref" data-doc="profile-sections">Profile Sections</a>), and the About and Story text, which only appears if you write it.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Officers with wider authority (kingdom officers and ORK administrators) can see everything a home-park officer can.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note about waiver scans:</strong> A waiver scan can be attached only when an officer first adds a brand-new player (the Add Player window has an optional Waiver File field). There is no page in the ORK where a scan is shown or downloaded, and there is no upload field on an existing profile. For a player already in the ORK, the signed paper stays with your park or kingdom, and the ORK records only the Waivered or Needs Waiver status. See <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The My Amtgard dashboard only appears when viewing your own profile. When you view another player, the profile opens to their <strong>About</strong> tab if they have written an About or Story section, and to the <strong>Awards</strong> tab otherwise. (A Legend\'s profile opens on the Memory Wall when it has one.)</blockquote>'
            },
            {
              id: 'editing-profile',
              title: 'Editing Your Profile',
              audience: 'player',
              related: ['forgot-password', 'profile-name-and-colors', 'heraldry', 'design-my-profile'],
              body: '<h2>Editing Your Profile</h2>' +
                '<p>You can update your account details from your profile page. Look for the pencil icon on the <strong>Player Details</strong> card in the sidebar and click it to open the Update Account modal. (On a phone the sidebar sits below the header and tabs, so scroll down to find the Player Details card. The pencil is always visible; you do not need to hover.)</p>' +
                '<h3>New Here? Privacy at a Glance</h3>' +
                '<p>Your <strong>persona</strong> is the character name you play under in Amtgard (for example &ldquo;Sir Corwin of the Hollow&rdquo;). It is what other players see and search for, and it does not have to be your real name. Many players, including younger players, use a persona and keep their real name off the site.</p>' +
                '<ul>' +
                '<li><strong>Public to anyone, even visitors who are not logged in:</strong> your persona, pronouns, photo and heraldry if you add them, home park, awards, titles, attendance history and class levels.</li>' +
                '<li><strong>Hidden unless you choose otherwise:</strong> your Given Name, Surname and email. Visitors who are not logged in never see them. Logged-in players see them only if you tick the matching box in Design My Profile <em>and</em> Restrict Mundane Name Visibility is off.</li>' +
                '<li><strong>Never public:</strong> your username and password. You and your officers can see your username. The profile page shows only a Waivered or Needs Waiver badge, never the waiver form itself.</li>' +
                '</ul>' +
                '<p>The full table is in <a href="#help/viewing-profile" class="orkdoc-xref" data-doc="viewing-profile">Viewing Your Profile</a>. You do not have to add a photo, a real name or an email to play.</p>' +
                '<h3>Fields You Can Edit</h3>' +
                '<ul>' +
                '<li><strong>Given Name</strong> and <strong>Surname</strong> &mdash; Your real name. Hidden from other players by default; you decide in the <strong>Name</strong> tab of Design My Profile whether logged-in players may see it (see <a href="#help/profile-name-and-colors" class="orkdoc-xref" data-doc="profile-name-and-colors">Your Display Name &amp; Name Font</a>). Officers with edit access to your home park can always see it, and so can officers above them (see Restrict Mundane Name Visibility below)</li>' +
                '<li><strong>Persona</strong> &mdash; Your Amtgard character name (required). If your persona is misspelled, you can fix it yourself: change it here and save. You do not need an officer. The ORK checks the new name against a profanity filter, and the change applies to your whole record (see the note below).</li>' +
                '<li><strong>Email</strong> &mdash; Used for password resets; keep this up to date. The field is not marked required, but without an email the Forgot Your Password email cannot reach you and an officer would have to reset your account in person (see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>).</li>' +
                '<li><strong>Username</strong> &mdash; Your login name (required). It has to be unique; if the name is taken, the save is refused with a message.</li>' +
                '<li><strong>Password</strong> &mdash; Enter a new password and confirm it to change; leave blank to keep your current password. Saving a new password sets it to expire two years from that day; the My Amtgard dashboard warns you before it does. If the two boxes do not match, the page says so and your password is not changed. Saving your details never touches your awards, attendance or other records. After changing your password, use the new one the next time you log in on any device. (The officer QR-code reset is different: it signs out your other sessions.)</li>' +
                '<li><strong>Pronouns</strong> &mdash; Choose from the dropdown of common pronouns. That is enough for most people. If yours are not listed, click <strong>Custom</strong>. It shows five lists to choose from (hold Ctrl or Command to pick more than one in a list), then click <strong>Apply</strong>. A preview shows the result before you save. For they/them choose: Subjective <em>they</em>, Objective <em>them</em>, Possessive <em>their</em>, Poss. Pronoun <em>theirs</em>, Reflexive <em>themselves</em>. For she/her choose <em>she</em>, <em>her</em>, <em>her</em>, <em>hers</em>, <em>herself</em>. (The possessive form goes before a noun, as in &ldquo;<em>their</em> sword&rdquo;; the possessive pronoun stands alone, as in &ldquo;the sword is <em>theirs</em>&rdquo;.) Pronouns appear on your public profile.</li>' +
                '<li><strong>How did you find us?</strong> &mdash; Optional. Pick what first brought you to Amtgard, change your answer, or set it back to <strong>Select</strong> to remove it. It never appears on your profile. See <strong>Who Sees Your &ldquo;How Did You Find Us?&rdquo; Answer</strong> below.</li>' +
                '<li><strong>Restrict Mundane Name Visibility</strong> &mdash; A checkbox that hides your real name and email from other players. Described in full below.</li>' +
                '</ul>' +
                '<h3>Uploading a Player Photo</h3>' +
                '<p>Your player photo appears as the circular avatar on your profile. To update it:</p>' +
                '<ol>' +
                '<li>On a computer, hover over your photo and click the <strong>camera icon</strong> that appears. On a phone or tablet there is no hover: the camera icon is always showing on the photo, so just tap it.</li>' +
                '<li>Choose an image file (JPEG, PNG, or GIF, maximum 1 MB &mdash; larger images are automatically resized)</li>' +
                '<li>Use the crop tool to adjust the framing</li>' +
                '<li>Click <strong>Upload</strong> to save</li>' +
                '</ol>' +
                '<p>A photo is optional. Until you add one, your profile shows a plain blank placeholder in its place. To take a photo down later, open the same camera window and click <strong>Remove Image</strong>. You can also frame an existing photo with Photo Focus in <a href="#help/design-my-profile" class="orkdoc-xref" data-doc="design-my-profile">Design My Profile</a>. See <a href="#help/heraldry" class="orkdoc-xref" data-doc="heraldry">Heraldry &amp; Images</a> for who can see photos.</p>' +
                '<h3>Administrative Fields (Officers Only)</h3>' +
                '<p>If you are an officer with edit permissions for this player\'s park, you will also see an <strong>Administrative</strong> section including <strong>Status</strong> (Visible/Retired), <strong>Waiver</strong> status, <strong>Park Member Since</strong> date, and <strong>Player Since (override)</strong>. Players do not see these on their own account.</p>' +
                '<h4>Correcting Player Since (Officers)</h4>' +
                '<p><strong>Player Since</strong> normally comes from the player&rsquo;s earliest sign-in on the ORK, so it is too recent for someone whose first years were never entered. To correct it, open <strong>Update Account</strong>, set <strong>Player Since (override)</strong> to the date they really started, and click <strong>Save Changes</strong>. The hint under the field shows their current first sign-in for comparison.</p>' +
                '<p>The date you set replaces the calculated one in three places: <strong>Player Since</strong> on the Player Details card, <strong>Amtgard Tenure</strong> on My Amtgard, and the &ldquo;First sign-in at Amtgard&rdquo; milestone. It does not add attendance or credits. Clear the field and save to go back to the calculated date.</p>' +
                '<h4>Which Pencil Does What (Officers)</h4>' +
                '<p>There is no separate &ldquo;Waiver pencil&rdquo;. Each card in the profile sidebar has its own control:</p>' +
                '<ul>' +
                '<li><strong>Player Details</strong> card, pencil &mdash; opens Update Account. Waiver (<strong>Waivered</strong> or <strong>No Waiver</strong>), <strong>Status</strong>, <strong>Park Member Since</strong> and <strong>Player Since (override)</strong> are changed here, in the Administrative section. The blue <strong>Waivered</strong> badge in the header changes when you save.</li>' +
                '<li><strong>Dues</strong> card, pencil (&ldquo;Add dues entry&rdquo;) &mdash; records a dues payment. Players who are not officers see a history icon on this card instead, which opens their dues history.</li>' +
                '<li><strong>Qualifications</strong> card, pencil &mdash; edits the player\'s Reeve and Corpora qualifications.</li>' +
                '<li>The <strong>Can\'t log in?</strong> row in Player Details &mdash; shows a QR code for an in-person password reset.</li>' +
                '</ul>' +
                '<p>Open the player\'s own profile page (search for their persona) to reach all of these; the controls only appear if you have edit access to that player\'s home park. See <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a> for what to record.</p>' +
                '<h3>Preferences</h3>' +
                '<p>The Update Account window also has a <strong>Preferences</strong> section with <strong>Basic Fonts</strong> and <strong>Use Dyslexia-friendly Fonts</strong>, which swap decorative fonts around the ORK for more readable ones. See <a href="#help/accessibility-fonts" class="orkdoc-xref" data-doc="accessibility-fonts">accessibility settings</a>.</p>' +
                '<h3>What you cannot change yourself</h3>' +
                '<p>Some parts of your record are kept by officers so that the history stays trustworthy:</p>' +
                '<ul>' +
                '<li><strong>Awards, titles and their dates</strong> &mdash; entered and corrected by the officers who give awards. If an old record is wrong or missing (a wrong date, no <em>Given By</em>, an award that never made it into the ORK), ask your park or kingdom officers to fix it. See <a href="#help/viewing-awards" class="orkdoc-xref" data-doc="viewing-awards">Viewing Your Awards</a>.</li>' +
                '<li><strong>Attendance</strong> &mdash; recorded by your Prime Minister or the person who ran sign-in.</li>' +
                '<li><strong>Your home park</strong> &mdash; if you have moved, ask the officers of the park you are joining; moving a player is an officer action. Your awards and attendance history come with you.</li>' +
                '<li><strong>Status, waiver and member-since date</strong> &mdash; the Administrative fields above.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> If you change your persona name, the new name shows everywhere your profile appears, including on awards and attendance records that were entered years ago under the old name, because those records point to you rather than storing a copy of the name. The rename is not applied &ldquo;going forward only&rdquo;, and the ORK shows no list of your earlier persona names, so tell your officers if people will need to recognise the old name. If you also play under more than one persona, or have a second account from long ago, tell your kingdom officers rather than making a new account &mdash; duplicate records can be combined into one with the <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merge Players</a> tool, which keeps the history together.</blockquote>' +
                '<h3>Restrict Mundane Name Visibility</h3>' +
                '<p>You can control whether your real (mundane) name is visible to others by toggling <strong>Restrict Mundane Name Visibility</strong> in the Update Account modal &mdash; this is a self-service setting you manage yourself. When it is on, other players cannot see your mundane name or email on your profile, even if the individual visibility toggles in <a href="#help/profile-name-and-colors" class="orkdoc-xref" data-doc="profile-name-and-colors">Your Display Name &amp; Name Font</a> are checked, and those toggles are greyed out.</p>' +
                '<h4>Exactly Who Still Sees Your Real Name and Email</h4>' +
                '<ul>' +
                '<li><strong>You</strong>, always.</li>' +
                '<li><strong>Officers with edit access to your home park</strong> &mdash; on the profile page, the code gives them your real name and email whether or not Restrict is on. That includes the park Monarch, Regent and Prime Minister of your home park (the park page lists who holds each office; Champion and Guildmaster of Reeves do not get this access just from the office unless someone has granted it), and the kingdom officers and ORK administrators above them.</li>' +
                '<li><strong>Other logged-in players</strong> &mdash; only if Restrict is off <em>and</em> you ticked Show Mundane First Name, Show Mundane Last Name or Show Email Address in Design My Profile. With Restrict on, never.</li>' +
                '<li><strong>Visitors who are not logged in</strong> &mdash; never.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The checkbox hint in the Update Account window and some other help text say &ldquo;only kingdom officers and ORK admins&rdquo;. On the profile page itself, officers of your home park can also see your real name, because they manage your record. If you need to keep your name from park officers too, leave the Given Name and Surname fields blank.</blockquote>' +
                '<h4>Who Sees Your &ldquo;How Did You Find Us?&rdquo; Answer</h4>' +
                '<p>You, officers with edit access to your home park, the kingdom officers above them, and ORK administrators can see and change it in the Update Account window. Officers of a park where you signed in as a new player, and of its kingdom, can also see it beside your persona in the <a href="#help/player-recruitment" class="orkdoc-xref" data-doc="player-recruitment">Player Recruitment</a> report, even if you have since moved. Other players and visitors never see it. If you would rather not say, leave it blank or choose <strong>Other / prefer not to say</strong>.</p>' +
                '<h3>Privacy Checklist for a New or Younger Player</h3>' +
                '<p><strong>This checklist, together with the &ldquo;who can see your name&rdquo; list just above it, is the single source of truth for privacy in this help library.</strong> Other articles link here instead of repeating it. Nothing here is required, and you can change any of it later. The settings below are the ones that decide what strangers can see. On a phone, every step is a tap.</p>' +
                '<ol>' +
                '<li>Choose a <strong>persona</strong> that is not your real name.</li>' +
                '<li>Open your profile (tap your persona name in the top bar, then <strong>View Profile</strong>), scroll to the <strong>Player Details</strong> card and tap its pencil.</li>' +
                '<li>Leave <strong>Given Name</strong> and <strong>Surname</strong> blank, or tick <strong>Restrict Mundane Name Visibility</strong> if you do fill them in. Restrict is off by default, but the &ldquo;show my name&rdquo; toggles in Design My Profile are also off by default, so other players see nothing until someone ticks them. Turning Restrict on is the extra lock that keeps those toggles from ever exposing the name.</li>' +
                '<li>Skip the photo, or use an image that is not a clear picture of the player (heraldry works well). Photos are public (see <a href="#help/heraldry" class="orkdoc-xref" data-doc="heraldry">Heraldry &amp; Images</a>).</li>' +
                '<li>Leave <strong>Show Email Address</strong> unticked in Design My Profile, and leave Feast Preferences off.</li>' +
                '<li>Tap <strong>Save</strong>.</li>' +
                '</ol>' +
                '<p>Remember that awards, attendance and class levels are public and cannot be hidden.</p>' +
                '<h3>Parents, Guardians and Younger Players</h3>' +
                '<p>The ORK has no age, birth-date or guardian field, and it has no &ldquo;linked parent account&rdquo;. A minor has the same kind of profile as everyone else. That means:</p>' +
                '<ul>' +
                '<li><strong>Who can manage the profile:</strong> the account holder (whoever knows the username and password) and the officers who manage that player\'s home park. There is no special guardian role. Many families keep the login together and the parent signs in with the player; whether that is allowed is your kingdom\'s or park\'s call, so ask your park officers.</li>' +
                '<li><strong>Where notices go:</strong> alerts such as dues, waiver and password expiry appear on the account\'s My Amtgard dashboard when someone signs in. The ORK does not email these alerts, and it has no separate guardian address to send them to.</li>' +
                '<li><strong>What the ORK emails:</strong> the only emails the ORK sends to the address on file are the Forgot Your Password reset message (its link expires in 24 hours) and, if the player links an Amtgard login account, a one-time claim code. Dues, waiver, award, court and event notices are never emailed. If you enter your own address on your child\'s account, those two messages are all you would receive, so you will not be notified about anything else that way.</li>' +
                '<li><strong>Waiver paper:</strong> the profile shows only a Waivered or Needs Waiver badge. The ORK does not display a waiver scan to anyone on the profile page. See <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>.</li>' +
                '<li><strong>Email:</strong> the field can hold any address you control, including a parent\'s, and the ORK does not check whose it is. It can also be left blank. The trade-off is that a password reset email can only reach an address on file; with no email, an officer must reset the account in person with a QR code (see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>).</li>' +
                '<li><strong>Waiver and paperwork:</strong> who signs for a minor is set by your kingdom and park. See <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>.</li>' +
                '</ul>' +
                '<p>For what a stranger can see on the profile, see the table in <a href="#help/viewing-profile" class="orkdoc-xref" data-doc="viewing-profile">Viewing Your Profile</a>.</p>'
            },
            {
              id: 'design-my-profile',
              title: 'Customizing Your Profile',
              audience: 'player',
              related: ['profile-name-and-colors', 'about-and-milestones', 'heraldry', 'dark-mode'],
              body: '<h2>Customizing Your Profile with Design My Profile</h2>' +
                '<p>The <strong>Design My Profile</strong> tool lets you personalize how your player profile looks to everyone who visits it &mdash; your colors, your display name, your photo, your story, and more. It is your profile, so make it feel like home.</p>' +
                '<h3>Opening the designer</h3>' +
                '<ol>' +
                '<li><strong>Design My Profile</strong> &mdash; Go to your own profile and click this button (it has a paint-palette icon) near the top of the page. A window opens with a row of tabs across the top.</li>' +
                '<li><strong>Pick a tab</strong> &mdash; Make your changes on any of the tabs described below.</li>' +
                '<li><strong>Save Changes</strong> &mdash; Click it at the bottom when you are done. To leave without saving, click <strong>Cancel</strong>, press Escape, or click outside the window.</li>' +
                '</ol>' +
                '<p>Officers and admins who can edit your profile will see the same button labeled <strong>Edit Profile Design</strong>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Not sure where to start? Try the <strong>Colors</strong> tab first &mdash; the visual change is instant and fun.</blockquote>' +
                '<h3>The tabs at a glance</h3>' +
                '<ul>' +
                '<li><strong>Welcome</strong> &mdash; a friendly overview that points you to the most popular customizations.</li>' +
                '<li><strong>About</strong> &mdash; write your bio and persona story (both support Markdown), toggle whether your beltline shows, and choose <strong>Show My Feast Preferences</strong> to display your saved diet, restrictions, and allergens on your About tab (off by default &mdash; turn it on only if you\'re comfortable making this public).</li>' +
                '<li><strong>Colors</strong> &mdash; choose your nameplate colors, gradient, pride flag, and heraldry overlay strength.</li>' +
                '<li><strong>Name</strong> &mdash; build your display name, add a pronunciation guide, pick a name font, and set persona display privacy.</li>' +
                '<li><strong>Photo Focus</strong> &mdash; pick the part of your photo that shows in your thumbnail.</li>' +
                '<li><strong>Milestones</strong> &mdash; choose which life events appear on your timeline and add your own.</li>' +
                '<li><strong>Icons</strong> &mdash; for Knights, choose which belt icon appears beside your name.</li>' +
                '</ul>' +
                '<h3>Colors &amp; nameplate</h3>' +
                '<p>The Colors tab shows a live preview of your hero header so you can see changes before saving. You can:</p>' +
                '<ul>' +
                '<li>Click a <strong>color preset</strong> swatch (Forest Green, Crimson Red, Royal Purple, and more) to set a matching background and accent in one tap.</li>' +
                '<li>Click a <strong>gradient preset</strong> to give your nameplate a two-color blend.</li>' +
                '<li>Set a <strong>Primary</strong> color (your hero background) and an <strong>Accent</strong> color (used for links, tab indicators, stat cards, and icons) by hand, either with the color picker or by typing a hex code.</li>' +
                '<li>Turn on <strong>Enable gradient</strong> and pick a <strong>Secondary</strong> color to blend your own custom gradient.</li>' +
                '<li>Expand <strong>Amtpride Nameplate</strong> to display a pride flag as your nameplate background. While a pride flag is active it overrides the custom colors; click a preset or <em>Go Back to Previous Color/Gradient</em> to turn it off.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> ORK ships with a <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">dark mode</a>. Your hero background is automatically shifted to a darker tint for dark-mode visitors, but your accent color shows as-is. Pick a medium or saturated accent &mdash; very pale or pastel colors can be hard to read on a dark card.</blockquote>' +
                '<h3>Heraldry overlay strength</h3>' +
                '<p>If you have heraldry uploaded, it can show through your hero background. Under <strong>Heraldry Overlay Strength</strong> choose how much of it appears:</p>' +
                '<ul>' +
                '<li><strong>Low</strong>, <strong>Medium</strong>, or <strong>High</strong> &mdash; a subtle blurred wash behind your name, increasing in intensity.</li>' +
                '<li><strong>Vignette</strong> &mdash; your heraldry stays sharp in the center and softly fades toward the edges.</li>' +
                '</ul>' +
                '<p>The preview at the top of the Colors tab updates live as you change this, so you can find the look you like.</p>' +
                '<h3>Photo Focus</h3>' +
                '<p>On the <strong>Photo Focus</strong> tab, move and resize the circle over your player photo to choose which part is used for your round thumbnail. (You will need a photo uploaded first.)</p>' +
                '<h3>Milestones &amp; Knight belt icons</h3>' +
                '<p>The <strong>Milestones</strong> tab lets you choose which automatic life events (first sign-in, reaching Level 6, earning Master, Paragon, Knight, or a title, serving as an officer, and more) appear on your timeline, switch to a compact list, reverse the order, and add your own custom milestones with a date and icon.</p>' +
                '<p>If you are a Knight, the <strong>Icons</strong> tab lets you choose the belt icon shown next to your name: the generic white belt (the default), your own earned knighthood belt(s) shown oldest first, or no belt at all.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your About and Story text each have a 10,000-character limit &mdash; plenty of room for a full persona tale. See the <a href="#help/about-and-milestones" class="orkdoc-xref" data-doc="about-and-milestones">About &amp; My Milestones</a> article for writing tips.</blockquote>'
            },
            {
              id: 'profile-name-and-colors',
              title: 'Your Display Name & Name Font',
              audience: 'player',
              related: ['design-my-profile', 'accessibility-fonts', 'editing-profile', 'custom-titles'],
              body: '<h2>Your Display Name, Pronunciation &amp; Name Font</h2>' +
                '<p>The <strong>Name</strong> tab inside <strong>Design My Profile</strong> controls how your persona name appears in your profile\'s hero header &mdash; including any titles you\'ve earned, how it\'s pronounced, the font it uses, and which of your details other members can see.</p>' +
                '<h3>Building your display name</h3>' +
                '<p>Your name is built from three pieces, with a live preview that updates as you type:</p>' +
                '<ul>' +
                '<li><strong>Prefix</strong> &mdash; a title that comes before your name (for example Syr or Lady).</li>' +
                '<li><strong>Core Name</strong> &mdash; your persona name.</li>' +
                '<li><strong>Suffix</strong> &mdash; a title or phrase that comes after your name (for example Esquire or &ldquo;the Realmstrider&rdquo;).</li>' +
                '</ul>' +
                '<p>The Prefix and Suffix dropdowns are pre-filled with titles you have actually earned in the ORK &mdash; your noble titles, plus <strong>Master</strong> or <strong>Paragon</strong> if you hold those awards. Just pick one from the list.</p>' +
                '<p>Use the small <strong>comma</strong> button between Core Name and Suffix to add a comma before your suffix &mdash; the difference between &ldquo;Feywild the Brewer&rdquo; and &ldquo;Feywild, Esquire&rdquo;.</p>' +
                '<h3>Using &ldquo;Other&hellip;&rdquo;</h3>' +
                '<p>If a title isn\'t in the dropdown, choose <strong>Other&hellip;</strong> and type it in. When you do, a reminder appears: only include name elements you are <em>entitled</em> to use. Claiming a title you have not been granted is not allowed, and officers can take action on profiles that do.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Custom prefixes and suffixes (and your pronunciation guide) are checked for profanity when you save. If something is flagged, you\'ll see a message and can adjust it before saving again.</blockquote>' +
                '<h3>Pronunciation guide</h3>' +
                '<p>Add a <strong>Pronunciation Guide</strong> to help others say your persona name correctly &mdash; for example, &ldquo;veh-ree-lah nigh-born&rdquo;. It appears in parentheses beneath your name.</p>' +
                '<h3>Name font</h3>' +
                '<p>Pick a decorative <strong>Name Font</strong> for your persona name in the hero header. Each option shows a sample so you can preview the look.</p>' +
                '<p>One thing to know: if a visitor has turned on a simple or reading-friendly font in their own <a href="#help/accessibility-fonts" class="orkdoc-xref" data-doc="accessibility-fonts">accessibility settings</a>, your decorative font won\'t be shown to them &mdash; they\'ll see your name in their preferred readable typeface instead. This keeps the ORK accessible for everyone.</p>' +
                '<h3>Persona display privacy</h3>' +
                '<p>At the bottom of the Name tab you control who can see your personal details:</p>' +
                '<ul>' +
                '<li><strong>Show Mundane First Name</strong></li>' +
                '<li><strong>Show Mundane Last Name</strong></li>' +
                '<li><strong>Show Email Address</strong></li>' +
                '</ul>' +
                '<p>By default these are hidden from the public. You can always see your own details, and officers who manage your record and ORK administrators can see your real name and email regardless of these settings. Visitors who are not logged in never see them, and a Legend\'s email is never shown.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Turning one of these on shares that detail with any logged-in user.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> If you have <strong>Restrict Mundane Name Visibility</strong> turned on in your account settings (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>), these toggles are disabled. Who can still see your name is listed in the <em>Privacy Checklist</em> and its neighbouring section in Editing Your Profile.</blockquote>'
            },
            {
              id: 'about-and-milestones',
              title: 'About & My Milestones',
              audience: 'player',
              related: ['design-my-profile', 'profile-name-and-colors', 'viewing-profile'],
              body: '<h2>About &amp; My Milestones</h2>' +
                '<p>The <strong>About tab</strong> on your player profile is your space to tell other Amtgarders who you are &mdash; both your real-world self and your persona. It also hosts <strong>My Milestones</strong>, a personal timeline of meaningful moments from your Amtgard journey.</p>' +
                '<h3>The About tab</h3>' +
                '<p>Your About tab can hold two free-form sections:</p>' +
                '<ul>' +
                '<li><strong>About [your persona]</strong> &mdash; a friendly introduction. Who you are, where you play, what you love about the game.</li>' +
                '<li><strong>Your Story</strong> &mdash; your persona\'s in-character background and tale.</li>' +
                '</ul>' +
                '<p>Both sections support <strong>Markdown</strong>, so you can add <strong>bold</strong> and <em>italic</em> text, headings, lists, links, and quotes without knowing any HTML. While editing, use the <strong>Write</strong> and <strong>Preview</strong> toggle to see exactly how your text will look before you save. There is a Markdown reference (the small &ldquo;?&rdquo; button) right next to each field if you need a refresher.</p>' +
                '<p>Each section holds up to <strong>10,000 characters</strong>, which is plenty of room for a thorough introduction and a rich backstory. A live character counter helps you keep track as you write.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your About sections render in both light and dark mode automatically. If you embed fixed colors, images, or tables via raw HTML, flip the site\'s theme toggle and preview your tab first &mdash; those custom bits may not read well on a dark background.</blockquote>' +
                '<h3>Editing your About tab</h3>' +
                '<p>When you are viewing <em>your own</em> profile, a small <strong>pencil button</strong> sits in the top-right corner of the About tab. It is always visible to you &mdash; even if your About sections are still empty &mdash; so you can start writing at any time. Clicking it opens the <strong>Design My Profile</strong> editor, where the About fields, milestone settings, colors, and more all live together.</p>' +
                '<h3>Quick Add snippets</h3>' +
                '<p>To help you get started, each About field offers a <strong>Quick Add</strong> button that drops a ready-made template into your text:</p>' +
                '<ul>' +
                '<li><strong>Find Me Links</strong> (on the About section) inserts a tidy list of social links &mdash; Facebook, Instagram, Amtwiki, and more &mdash; for you to fill in with your own handles.</li>' +
                '<li><strong>Signature Quote</strong> (on the Story section) inserts a formatted quote block you can personalize.</li>' +
                '</ul>' +
                '<p>Each snippet includes a short reminder to edit the placeholder text before saving, then delete the reminder itself.</p>' +
                '<h3>Remember: your About tab is public</h3>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Everything in your About sections is visible to the public &mdash; a yellow notice at the top of the About editor says the same. Please keep the content appropriate &mdash; kingdom and park officers can take action on your profile if impermissible content is added.</blockquote>' +
                '<h3>My Milestones</h3>' +
                '<p><strong>My Milestones</strong> is a timeline of memorable moments that appears at the bottom of your About tab. ORK fills part of it in for you automatically &mdash; things like your first sign-in, reaching Level 6, earning Master, Paragon, Knight, or a title, becoming or taking an associate (once the association is confirmed; see <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>), and serving as an officer. You choose which of these types appear using the on/off toggles in the Milestones section of the Design editor.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Automatic milestones are built from what is recorded in the ORK, so they can only be as complete as the records. If your earliest years of play were never entered, or an old award has a missing or odd date, the timeline will show that gap. Ask your officers to correct the underlying record (for your first sign-in they can set your <strong>Player Since</strong> date), or add a custom milestone of your own to fill in the story.</blockquote>' +
                '<h3>Adding your own milestones</h3>' +
                '<p>Beyond the automatic entries, you can add your own <strong>custom milestones</strong> to mark moments that matter to you. In the Milestones section of the Design editor, each custom milestone needs:</p>' +
                '<ul>' +
                '<li>A short <strong>description</strong> of what happened (up to 500 characters).</li>' +
                '<li>A <strong>date</strong>.</li>' +
                '<li>An <strong>icon</strong>, chosen from a picker of pre-made options &mdash; stars, trophies, crowns, dragons, shields, instruments, paint brushes, and many more &mdash; so each milestone gets a fitting little symbol on your timeline.</li>' +
                '</ul>' +
                '<p>Click <strong>Add</strong> and your milestone joins the list right away. You can delete any custom milestone you no longer want from the same list.</p>' +
                '<h3>Sort order</h3>' +
                '<p>By default your timeline runs oldest to newest. Turn on <strong>Show newest first</strong> to flip it so your most recent moments appear at the top. The custom milestones list in the editor follows the same order you choose, so what you see while editing matches what visitors see.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Custom milestones are a wonderful way to celebrate meaningful moments in your Amtgard story &mdash; please keep them accurate, especially anything involving awards, titles, and other recognitions. A reminder banner above the list says the same. Descriptions are also screened, and anything containing profanity will be rejected.</blockquote>'
            },
            {
              id: 'profile-sections',
              title: 'Profile Sections',
              audience: 'player',
              related: ['working-with-tables', 'viewing-awards', 'how-attendance-works', 'amtgard-classes'],
              body: '<h2>Profile Sections</h2>' +
                '<p>Your player profile is organized into tabs. Each tab contains a sortable table of records.</p>' +
                '<h3>Awards Tab</h3>' +
                '<p>Lists the awards you have received (titles and officer roles are on the Titles tab), with columns for <strong>Award</strong>, <strong>Rank</strong> (for ladder awards), <strong>Date</strong>, <strong>Given By</strong> (who bestowed it), <strong>Given At</strong> (the park or event), <strong>Note</strong>, and <strong>Entered By</strong> (who recorded it, usually an officer). Click any column header to sort. Above the table, ladder awards show a progress bar for each order you hold; click one to filter the table to just that order.</p>' +
                '<p>Older records can be incomplete, and the ORK shows that honestly rather than guessing. A blank <strong>Date</strong> or <strong>Given By</strong> means the original entry never had one. A squire, page or similar title with no giver shows <em>(Unknown)</em> with a <strong>?</strong> that explains the persona was never set on the record. A <strong>~</strong> in front of a ladder rank, and a warning triangle beside the progress bars, mean you have historically imported awards that may not be fully reconciled, so the bars may not match your real history. See <a href="#help/viewing-awards" class="orkdoc-xref" data-doc="viewing-awards">Viewing Your Awards</a> for how to get these corrected.</p>' +
                '<h3>Titles Tab</h3>' +
                '<p>Shows titles (like Lord, Lady, Baronet, etc.), beltline titles (Squire, Man-at-Arms, Page and Apprentice, which you can record yourself with <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>), Masterhoods and knighthoods, and officer roles (like Monarch, Regent, Prime Minister). Each row has the same columns as the Awards tab. Officer roles are recorded here as historical entries, with the date and who it was recorded by.</p>' +
                '<h3>Attendance Tab</h3>' +
                '<p>Your complete attendance history at park days and events. Each row shows the <strong>Date</strong>, <strong>Park</strong>, <strong>Event</strong> (if applicable), <strong>Class</strong> you played, and the number of <strong>Credits</strong> earned. Click column headers to sort by any field. Sign-ins recorded as online show a small wifi icon (hover over it to see &ldquo;Signed in online&rdquo;), and the CSV export includes an <strong>Online</strong> column.</p>' +
                '<h3>Recommendations Tab</h3>' +
                '<p>Shows all open award recommendations for this player &mdash; awards that someone has suggested the player should receive. Each recommendation shows the <strong>Award</strong>, suggested <strong>Rank</strong>, the <strong>Recommender</strong>, and any notes they included. Officers can delete recommendations from this tab. Recommendations are shown to logged-in players only, and your kingdom can limit it so that players see just their own; see <a href="#help/award-recommendations" class="orkdoc-xref" data-doc="award-recommendations">Award Recommendations</a> for who sees what.</p>' +
                '<h3>Notes Tab</h3>' +
                '<p>This tab is hidden from the public view of a profile. Officers who manage the player use it for administrative notes. On your own profile it appears only if you have <strong>historically imported notes</strong> &mdash; notes carried over from earlier versions of the ORK. These often hold things that never made it into the structured award records, such as a title or award from the old system.</p>' +
                '<p>If a note is still relevant, ask your Monarch or Prime Minister to reconcile it into your Awards or Titles. Once everything has been dealt with, you can use <strong>click here to close out your notes tab</strong> on the tab itself.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Closing out your notes tab cannot be undone. Make sure nothing in it still needs to be reconciled first.</blockquote>' +
                '<h3>Class Levels Tab</h3>' +
                '<p>Displays your level in each Amtgard class, calculated from attendance credits. The table shows the class name, total credits earned, reconciled credits (imported from older records), and your computed level (1 through 6). Classes where you have earned the Paragon award are specially marked.</p>' +
                '<p>A badge next to the class name shows where you stand:</p>' +
                '<ul>' +
                '<li><strong>Soon to Level!</strong> &mdash; You are within two credits of your next level in that class</li>' +
                '<li><strong>Leveled Up!</strong> &mdash; You have just reached a new level</li>' +
                '<li><strong>Level 6</strong> &mdash; You have reached the highest level in that class</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Every tab\'s table can be sorted, searched, paged, and exported to CSV. See <a href="#help/working-with-tables" class="orkdoc-xref" data-doc="working-with-tables">Working with Tables</a> in Getting Started.</blockquote>'
            },
            {
              id: 'heraldry',
              title: 'Heraldry & Images',
              audience: 'player',
              related: ['design-my-profile', 'editing-profile', 'managing-park', 'managing-units'],
              body: '<h2>Heraldry &amp; Images</h2>' +
                '<p>Your player profile can show three images: a <strong>player photo</strong>, a <strong>heraldry</strong> image, and an optional <strong>hero banner</strong>. Understanding the difference helps you set up your profile.</p>' +
                '<h3>Player Photo</h3>' +
                '<p>Your player photo is the circular image that appears in the top-left of your profile hero. This is typically a photo of you (in or out of costume). It appears next to your persona name throughout the ORK.</p>' +
                '<h3>Heraldry</h3>' +
                '<p>Heraldry is your character\'s coat of arms or personal device &mdash; an image that represents your Amtgard persona. Your heraldry appears in the <strong>Heraldry</strong> card in the sidebar, and as the background of your profile hero section unless you add a hero banner.</p>' +
                '<h3>Uploading Images</h3>' +
                '<p>To upload or change your photo or heraldry:</p>' +
                '<ol>' +
                '<li>On a computer, hover over the image and click the <strong>camera icon</strong> that appears. On a phone or tablet the camera icon is always showing, so tap it.</li>' +
                '<li>Choose a file &mdash; accepted formats are <strong>JPEG</strong>, <strong>PNG</strong>, or <strong>GIF</strong></li>' +
                '<li>Maximum file size is <strong>1 MB</strong> (larger images are automatically resized to fit)</li>' +
                '<li>Use the crop tool to frame the image, then click <strong>Upload</strong></li>' +
                '</ol>' +
                '<p>You can also remove an existing image by clicking the <strong>Remove Image</strong> button in the upload modal (it appears only when an image is already set) and confirming with <strong>Yes, Remove</strong>.</p>' +
                '<h3>Who Sees Your Photo?</h3>' +
                '<p>Your player photo and heraldry are <strong>public</strong>: they show on your profile to anyone who opens it, including visitors who are not logged in. The photo is optional. If you never add one, a plain blank placeholder image shows instead. You can remove a photo you already uploaded at any time (see above), and officers with edit permissions for your park can also change or remove your images.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Anything you upload is visible to the public internet. For a younger player, or anyone who would rather not be recognised, consider using heraldry or artwork instead of a photo of a face. Real name and email are handled separately and are hidden by default; see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>.</blockquote>' +
                '<h3>Parks, Kingdoms and Units</h3>' +
                '<p>Parks, kingdoms and units each have their own heraldry (the logo shown at the left of their page header) and can also have a banner. The steps are the same as above, except for who can do them and where the button is:</p>' +
                '<ul>' +
                '<li><strong>Park</strong> &mdash; On the park page, click the camera icon on the heraldry image in the header, choose a JPG, GIF or PNG (transparent images are accepted) and confirm. The button shows only to park officers with the higher &ldquo;create&rdquo; access (see <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>). There is no kingdom approval step: the image changes when you save. The park page header also has <strong>Add Banner Image</strong>.</li>' +
                '<li><strong>Kingdom</strong> &mdash; Same pattern on the kingdom page: a camera button on the heraldry, and <strong>Add Banner Image</strong> in the header, for those who can edit the kingdom.</li>' +
                '<li><strong>Unit (company or household)</strong> &mdash; Open the unit page and click the camera button on the unit\'s logo to open <strong>Update Heraldry</strong>. Choose a JPG, GIF or PNG, then save, or use <strong>Remove Heraldry</strong> to take it off. Unit managers can do this (see <a href="#help/managing-units" class="orkdoc-xref" data-doc="managing-units">Managing Units</a>). On touch screens the camera button is always visible. <strong>Size:</strong> the unit window has no crop or resize step, and the server quietly ignores an image larger than roughly 340 KB (the page may still say &ldquo;Updated!&rdquo;). <strong>Units differ from your personal heraldry (1 MB, auto-resized, crop tool): keep a unit logo under 300 KB.</strong> Use a small, roughly square logo under about 300 KB, and if the old image is still showing after you save, shrink the file and try again. Transparent PNGs keep their transparency and have blank edges trimmed.</li>' +
                '</ul>' +
                '<h4>Heraldry vs Banner (Park, Kingdom and Unit Pages)</h4>' +
                '<table><thead><tr><th></th><th>Heraldry (logo)</th><th>Banner</th></tr></thead><tbody>' +
                '<tr><td>What it is</td><td>The emblem or coat of arms of the park, kingdom or unit</td><td>An optional wide image, 1800 &times; 240 recommended</td></tr>' +
                '<tr><td>Where it shows</td><td>On the left of the page header, and in lists and cards that show the group\'s logo</td><td>Behind the header, replacing the heraldry background</td></tr>' +
                '<tr><td>Required?</td><td>No</td><td>No</td></tr>' +
                '<tr><td>Formats</td><td>JPG, GIF, PNG</td><td>JPG, PNG</td></tr>' +
                '</tbody></table>' +
                '<p>When a banner is set, the <strong>Show Park / Kingdom / Unit Heraldry on Left</strong> switch decides whether the logo still sits on top of it.</p>' +
                '<h3>Custom Hero Banners</h3>' +
                '<p>A hero banner is a wide image that stretches across the top of a profile, behind the name. Banners are available on <strong>Player</strong>, <strong>Park</strong>, <strong>Kingdom</strong>, and <strong>Unit</strong> (company and household) profiles. When a banner is set, it replaces the heraldry background in the hero.</p>' +
                '<p>To add one, click <strong>Add Banner Image</strong> in the profile hero (it reads <strong>Update Banner Image</strong> once a banner exists). In the window that opens:</p>' +
                '<ol>' +
                '<li>Read the sizing guide. The recommended size is <strong>1800 &times; 240 pixels</strong> (a 7.5:1 ratio). Click <strong>Download blank template</strong> to get a PNG at exactly that size to design on.</li>' +
                '<li>Choose your display settings (see below).</li>' +
                '<li>Click to choose a banner image &mdash; <strong>JPG</strong> or <strong>PNG</strong>, maximum <strong>1 MB</strong> (larger images are automatically resized).</li>' +
                '<li>Drag the image to frame it. Translucent shapes show where the logo, name, badges, and breadcrumb will sit, and dashed lines mark the middle band that phones show.</li>' +
                '<li>Click <strong>Use This View</strong> to save, or <strong>Back</strong> to pick a different image.</li>' +
                '</ol>' +
                '<h3>Safe Zones</h3>' +
                '<p>The left side and bottom edge of the banner are covered by the logo, title, badges, and breadcrumb, so keep important art toward the <strong>right side</strong>. On phones the banner is cropped to roughly the <strong>middle third</strong>, so keep your main subject centered if you want it to show on mobile.</p>' +
                '<h3>Banner Display Settings</h3>' +
                '<ul>' +
                '<li><strong>Show Persona Avatar on Left</strong> (players), <strong>Show Park Heraldry on Left</strong>, <strong>Show Kingdom Heraldry on Left</strong>, or <strong>Show Unit Heraldry on Left</strong> &mdash; When off, the logo or photo is hidden and the name moves left, so more of the banner shows.</li>' +
                '<li><strong>Apply Vignette Effect</strong> &mdash; Adds a soft blur and darkening over the covered areas so the text on top stays readable.</li>' +
                '</ul>' +
                '<p>Once a banner is uploaded, the same window also offers <strong>Adjust Image Framing</strong> to reposition it, <strong>Save settings only</strong> to change the toggles without uploading again, and <strong>Remove Banner</strong>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> You can only edit images on your own profile. Officers with edit permissions for your park can also update your images. Park, kingdom, and unit banners are managed by the officers or managers who can edit that profile.</blockquote>'
            },
            {
              id: 'waivers-dues',
              title: 'Waivers & Dues',
              audience: 'player',
              related: ['qualtests-taking', 'viewing-profile', 'managing-park', 'editing-profile', 'player-admin', 'voting-eligibility'],
              body: '<h2>Waivers &amp; Dues</h2>' +
                '<p>Waivers and dues are important parts of your Amtgard membership. Your profile tracks both so you and your officers can stay on top of them.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Which parts are for me?</strong> If you are a player, read <strong>Waivers</strong> and <strong>If your profile says Needs Waiver</strong>, then the first paragraph of <strong>Dues</strong>, and you can stop there. <strong>Minors and Guardians</strong> is for parents and guardians. Anything headed <strong>(park officers)</strong> is for officers only. <strong>Qualifications</strong> at the end covers the Reeve and Corpora card.</blockquote>' +
                '<h3>Waivers</h3>' +
                '<p>A waiver is a liability document that you sign at your local park acknowledging the physical nature of Amtgard activities. Having a waiver on file is required for participation.</p>' +
                '<p>Your waiver status appears as a badge on your profile:</p>' +
                '<ul>' +
                '<li><strong>Waivered</strong> (blue badge) &mdash; Your park has a waiver on file for you</li>' +
                '<li><strong>Needs Waiver</strong> (yellow badge) &mdash; No waiver is on file; speak with your park officers to get one signed</li>' +
                '</ul>' +
                '<h4>If your profile says Needs Waiver</h4>' +
                '<ol>' +
                '<li>Find your park&rsquo;s officers in the <strong>Officers</strong> box on your park&rsquo;s page. The Prime Minister is usually the right person for waivers and dues. At your next park day, tell any park officer you need to sign a waiver. Ask them which form your kingdom uses and whether you need to bring ID.</li>' +
                '<li>Sign the paper form. Nothing is signed or uploaded by you in the ORK itself.</li>' +
                '<li>The officer marks you <strong>Waivered</strong> on your profile. The badge changes to <strong>Waivered</strong> the next time your profile page loads. There is no review queue or waiting period in the ORK; it changes as soon as the officer saves it.</li>' +
                '</ol>' +
                '<p>On your own My Amtgard dashboard, a missing waiver shows up as an alert reading <strong>No waiver on file at your park.</strong></p>' +
                '<p><strong>Can you play until it is fixed?</strong> The ORK does not block anyone from being signed in to a park day because of a missing waiver. Whether you may take part, and what the park does about it, is decided by your park and kingdom, so ask the officer running the day.</p>' +
                '<p><strong>Coming back after a long break, or moving parks?</strong> The waiver flag stays on your player record, so it may still read <strong>Waivered</strong> from years ago. Whether an old waiver is still good is your kingdom&rsquo;s policy, not something the ORK checks, so ask the officers at your new park whether you should sign a fresh one. If two records of yours are merged into one, the record that is kept keeps its own waiver status; the status of the record that was removed does not carry across. Ask an officer to check it afterwards.</p>' +
                '<p>Waiver status is managed by your park officers &mdash; they update it in the ORK after you sign a physical waiver at your park. The ORK only records a yes or no. It does not show the waiver form itself, and it does not replace your kingdom&rsquo;s own waiver policy, which decides who must sign, on what form, and how long a signed waiver stays good.</p>' +
                '<h4>Marking a waiver on file (park officers)</h4>' +
                '<ol>' +
                '<li>Open the player&rsquo;s profile and click the pencil icon on the <strong>Player Details</strong> card to open <strong>Update Account</strong>.</li>' +
                '<li>Scroll to the <strong>Administrative</strong> section (you only see it if you have edit authority over the player&rsquo;s park). Under <strong>Waiver</strong>, choose <strong>Waivered</strong>. The other choice is <strong>No Waiver</strong>.</li>' +
                '<li>Click <strong>Save Changes</strong>.</li>' +
                '</ol>' +
                '<p>A scan is not required. On an existing profile the <strong>Waiver</strong> setting is just that yes/no choice; there is no upload field in the Update Account window. When you add a brand-new player from the park or kingdom page, the <strong>Create Player</strong> window (older text calls it Add Player) has an optional <strong>Waiver File</strong> field (PDF, PNG, JPG, or GIF) that appears once you answer <strong>Waivered</strong> Yes. Keep the signed paper the way your kingdom requires either way.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> <strong>Reset Waivers</strong> is a different button. It lives in the <strong>Operations</strong> area of a park&rsquo;s or kingdom&rsquo;s Admin panel and sets every player in that park or kingdom back to <strong>No Waiver</strong> at once. It cannot be undone, and it is not how you mark one player. Only use it when your kingdom has agreed to a fresh waiver round, for example a new waiver form.</blockquote>' +
                '<h3>Minors and Guardians</h3>' +
                '<p>The ORK has no age, birth date, or guardian field on a player&rsquo;s record. A player who is a minor is simply <strong>Waivered</strong> or <strong>Needs Waiver</strong> like anyone else. A waiver signed by a parent or guardian is recorded exactly the same way as any other: an officer marks the player <strong>Waivered</strong>. Who signs for a minor, what ID or paperwork is needed, and where the signed paper is kept are decided by your kingdom and park, not by the ORK.</p>' +
                '<p><strong>Checking as a parent or guardian.</strong> You do not need your child&rsquo;s password. Open their profile page and look at the badges at the top: it reads <strong>Waivered</strong> once an officer has recorded it. The ORK never shows the waiver form itself, and it does not record who signed it or when, so for anything beyond the badge, ask the park officers. If it still says <strong>Needs Waiver</strong> after you signed, tell an officer so they can fix it.</p>' +
                '<p><strong>Who are the park officers?</strong> Your park&rsquo;s page lists its officers (Monarch, Regent, Prime Minister and others). For waivers and dues the Prime Minister is usually the right person, and the Monarch can point you to the right one. The ORK does not tell you whether a message works better than showing up, so check how your park prefers to be contacted; the waiver itself is signed on paper, so plan to see an officer at a park day.</p>' +
                '<h4>When a minor turns 18</h4>' +
                '<p>Nothing happens automatically in the ORK, because it does not store a birth date. The same player record, with all its attendance, awards, and dues, simply continues. Whether a new adult waiver is needed, and when, is your kingdom&rsquo;s policy; an officer updates the waiver flag after it is signed. The ORK has no parent-to-child account link either. The account belongs to whoever holds its username and password, so the new adult should sign in and change the <strong>Email</strong> and password in <strong>Update Account</strong> so that resets and account access go to them. They can also review the privacy settings in <a href="#help/profile-name-and-colors" class="orkdoc-xref" data-doc="profile-name-and-colors">Your Display Name &amp; Name Font</a>.</p>' +
                '<h4>What the ORK keeps about a player</h4>' +
                '<p>The ORK does not collect location or a real birth date. Here is what a record can hold:</p>' +
                '<ul>' +
                '<li>Account details the player or an officer enters: persona, given name and surname, email, username, pronouns, photo, heraldry, and an optional &ldquo;How did you find us?&rdquo; answer (seen only by the player and officers). The real name and email are hidden from other players by default; who can see them, and how to lock them down, is set out once in the <em>Privacy Checklist</em> in <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>. Officers are advised to turn Restrict on for anyone under 18.</li>' +
                '<li>Officer-entered records: park, waiver yes/no, dues entries, qualifications, attendance (which park, which day, which class), awards and titles, and a first-credit date (the <strong>Amtgard Birth Date</strong> label on some screens). Despite the name, it is just the day the player first got Amtgard credit, like an Amtgard start date. It is not a personal birthday, and the ORK has no field for one.</li>' +
                '<li>Administrative notes. The Notes tab is hidden from the public view of the profile, and is visible only to the player and to officers with edit authority over their park or kingdom. Most notes are carried over from older versions of the ORK, but those officers can also add a note with a title, optional description and dates (the Add Note form suggests examples such as a promotion or a warning). Nothing else about a player is collected beyond what this list shows.</li>' +
                '</ul>' +
                '<p>See <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a> and <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a> for the details. There is no separate privacy policy page in the ORK that these help articles can link to.</p>' +
                '<h4>Leaving Amtgard</h4>' +
                '<p>Officers with edit authority can set a player&rsquo;s <strong>Status</strong> to <strong>Retired</strong> in the Administrative section of Update Account; <strong>Visible</strong> is the normal setting. That marks the account as no longer active. The ORK has no button for deleting a player record or for a player to request deletion, and its history (attendance, awards) is deliberately kept. If you want a record removed or hidden further, ask your kingdom officers or an ORK administrator; whether they will do it is a decision for them, not something this guide can promise.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A &ldquo;Waivered&rdquo; badge means a park officer marked it so. It is not a legal record by itself, so keep the signed paper waiver the way your kingdom requires.</blockquote>' +
                '<h3>Dues</h3>' +
                '<p><strong>Do dues apply to me?</strong> Whether your park or kingdom charges dues, how much, and what you get for them (if any) is set by your kingdom, not the ORK. The ORK only records that dues were paid; it does not take payments and does not record an amount. Some parks add a link or instructions for paying online (see <em>Paying Your Dues</em> below). If nobody has asked you, you can simply ask a park officer whether your park collects dues (the Prime Minister is usually the right one; officers are listed on your park&rsquo;s page). If you never pay, your badge reads <strong>No Dues on File</strong> or <strong>Dues Expired</strong> and nothing is switched off in the ORK. What it can affect is set elsewhere, such as <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a> and your kingdom&rsquo;s own rules.</p>' +
                '<p>Dues are periodic membership payments made to your park. Your dues status appears as a badge at the top of your profile, and the <strong>Dues</strong> card in the profile sidebar lists each park where you currently have dues that are still running and the date they are paid through.</p>' +
                '<ul>' +
                '<li><strong>Dues Paid</strong> (green badge) &mdash; You have dues that have not yet run out. In the last 30 days before they end the badge also shows how many days are left.</li>' +
                '<li><strong>Dues Expired</strong> (gray badge) &mdash; You have had dues, but none are still running.</li>' +
                '<li><strong>No Dues on File</strong> (gray badge) &mdash; No dues have ever been recorded for you.</li>' +
                '<li><strong>Dues for Life</strong> &mdash; If an officer has recorded a lifetime dues payment for you, the card shows <strong>Lifetime</strong> instead of a date and the badge stays green.</li>' +
                '</ul>' +
                '<p>Each dues entry belongs to the park you were in when an officer entered it, and the entry stays with that park if you transfer later. The length of a normal entry comes from your kingdom&rsquo;s dues period (months or weeks), and the officer can change the number when they add it. The Dues card only lists entries that are still running; once they lapse it reads <strong>No dues records</strong>, but nothing is lost &mdash; the full history is still there.</p>' +
                '<p>Any logged-in user viewing a profile can open the full dues history (every entry, with its park, start date, paid-through date, and whether it was revoked) from the history icon on the Dues card. A park officer with edit authority over your park sees a pencil icon instead. It opens <strong>Add Dues Entry</strong>, which shows the same history above the form, with a <strong>Revoke</strong> button on each entry that has not been revoked.</p>' +
                '<p><strong>Families and visiting.</strong> Each player is tracked separately, so a parent and child each have their own dues entries. The ORK has no family rate, and any combined price is your kingdom&rsquo;s own policy. An entry belongs to the park of the player when the officer enters it. Visiting another park does not create a charge in the ORK. For example, if you are a member of Park A and have dues there through June 30, your Dues card lists Park A with that date. If you later transfer to Park B and pay there, the card lists both Park B and, while it is still running, Park A. Each shows its own paid-through date.</p>' +
                '<h4>Paying Your Dues</h4>' +
                '<p>If your home park has set it up, a button appears in the <strong>Dues</strong> card on your own profile and in the reminder shown when your dues are ending or have lapsed. Only you see the button on your profile.</p>' +
                '<ul>' +
                '<li><strong>Pay dues</strong> &mdash; opens your park&rsquo;s instructions and a payment button. For PayPal, Cash App, Venmo or another website, the button opens that site in a new tab. For Zelle, it copies the email or phone number to send to; then open your bank&rsquo;s app and choose Zelle.</li>' +
                '<li><strong>How to renew</strong> &mdash; your park collects dues in person. It names your Prime Minister and links to their profile.</li>' +
                '</ul>' +
                '<p>If there is no button, your park has not set this up, so see your Prime Minister.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> You pay your park, not the ORK, and the ORK cannot tell that you paid. Your badge changes only after an officer records the payment, so follow your park&rsquo;s instructions about what to write in the payment note.</blockquote>' +
                '<p><strong>Park officers:</strong> see <a href="#help/dues-payment-setup" class="orkdoc-xref" data-doc="dues-payment-setup">Setting Up Dues Payment</a> to turn this on for your park.</p>' +
                '<h4>Adding a Dues Entry (park officers)</h4>' +
                '<p>You need edit authority over the player&rsquo;s park. The ORK records only when dues were paid and how far they run, not the amount, the payment method, or whether it was cash, so keep your own books for money.</p>' +
                '<ol>' +
                '<li>Open the player&rsquo;s profile and click the pencil icon on the <strong>Dues</strong> card.</li>' +
                '<li>Set <strong>Date Paid</strong>. It starts as today.</li>' +
                '<li>Set <strong>Months</strong> (or <strong>Weeks</strong>, if your kingdom counts in weeks). It starts at your kingdom&rsquo;s dues period, and the paid-through date previews below it.</li>' +
                '<li>Choose <strong>Dues For Life</strong> <strong>Yes</strong> only for a lifetime payment. The default is <strong>No</strong>.</li>' +
                '<li>Click <strong>Add Dues</strong>.</li>' +
                '</ol>' +
                '<p><em>Example:</em> a player pays on March 1 and your kingdom&rsquo;s dues period is 6 months. Leave <strong>Date Paid</strong> as March 1 and <strong>Months</strong> as 6; the preview shows the paid-through date of September 1. If they prepaid a full year, change <strong>Months</strong> to 12. There is no separate field for park dues versus kingdom dues; the entry is saved against the player&rsquo;s current park and kingdom.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> A mistaken entry cannot be edited. Revoke it from the same window and enter a correct one. A revoked entry stays in the history, marked as revoked, and stops counting. Whether a player pays at a park, at the kingdom, or once for life is your kingdom&rsquo;s own policy; the ORK just records what the officer enters.</blockquote>' +
                '<h4>Dues Reminders</h4>' +
                '<p>For the 30 days before your dues end, and for 30 days after they lapse, the ORK shows a reminder on your My Amtgard dashboard and a notice you can dismiss for the session. If your park has set up a way to pay, the reminder includes a <strong>Pay dues</strong> or <strong>How to renew</strong> button. After that window it stops reminding you. Players with lifetime dues, or with no dues on file, are not reminded.</p>' +
                '<p>Officers can list who is current from the <strong>Dues Paid</strong> report in the Reports menu of the park or kingdom page, and from the <strong>Waivered</strong> and <strong>Unwaivered</strong> reports for waivers. Your dues and waiver also feed <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a>.</p>' +
                '<h3>Qualifications</h3>' +
                '<p>The <strong>Qualifications</strong> card in your profile sidebar tracks two certifications:</p>' +
                '<ul>' +
                '<li><strong>Reeve Qualified</strong> &mdash; Indicates you have passed the rules test and can referee games</li>' +
                '<li><strong>Corpora Qualified</strong> &mdash; Indicates you have passed the organizational rules test</li>' +
                '</ul>' +
                '<p>On the card, each one reads <strong>No</strong>, <strong>Until</strong> with a date, <strong>Expired</strong> with the date it ended, or <strong>No end date</strong> when an officer set it by hand without an expiry. A qualification does not switch itself off when the date passes; the card just changes to <strong>Expired</strong>, so check the date rather than assuming. Officers with edit authority over your park can set them by hand with the pencil icon (<strong>Edit Qualifications</strong>: <strong>Reeve Qualified</strong> or <strong>Corpora Qualified</strong> Yes or No, plus <strong>Qualified Until</strong>). If your kingdom runs its tests in the ORK, a <strong>Take Tests</strong> button on the card lets you take the Reeve&rsquo;s Test or Corpora Test yourself; a pass updates the card automatically. See <a href="#help/qualtests-taking" class="orkdoc-xref" data-doc="qualtests-taking">Taking a Qualification Test</a> for details.</p>' +
                '<p><strong>Reminders.</strong> Unlike dues, the ORK does not send or show any reminder before a Reeve or Corpora qualification ends. The only signal is the <strong>Until</strong> date on the Qualifications card, which turns to <strong>Expired</strong> after that date. Check the card yourself, and plan to retake before it lapses. If you qualified before the ORK tests existed, ask a park officer with edit authority (usually the Prime Minister or Monarch) to enter it with the pencil icon, and ask your kingdom what proof it wants to see.</p>' +
                '<p>New to refereeing? <a href="#help/becoming-a-reeve" class="orkdoc-xref" data-doc="becoming-a-reeve">Becoming a Reeve</a> pulls the test, the card, and the related help together.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> What the qualification is worth is set by your kingdom&rsquo;s Corpora, not by the ORK. For example, who may referee, how long a Reeve qualification lasts, and whether the test is open-book are kingdom decisions. The ORK records the result and the date.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If your My Amtgard dashboard shows an alert about lapsed dues or a missing waiver, reach out to your park&rsquo;s Prime Minister (or any officer listed on your park&rsquo;s page) to get current.</blockquote>'
            }
          ]
        },

        {
          id: 'parks',
          title: 'Parks',
          icon: 'fas fa-tree',
          articles: [
            {
              id: 'park-overview',
              title: 'Park Profile Overview',
              audience: 'player',
              related: ['park-schedule', 'park-events-players', 'kingdom-overview', 'managing-park'],
              body: '<h2>Park Profile Overview</h2>' +
                '<p>A <strong>park</strong> is your local Amtgard chapter — the group of players who meet regularly in your area to play. Every park belongs to a kingdom (a larger regional organization) and has its own profile page in the ORK.</p>' +
                '<h3>What You See on a Park Profile</h3>' +
                '<p>When you visit a park profile, the top of the page displays a <strong>hero header</strong> with the following information:</p>' +
                '<ul>' +
                  '<li><strong>Park name</strong> and park title (Shire, Barony, Duchy, etc.)</li>' +
                  '<li><strong>Heraldry</strong> — the park\'s coat of arms or logo</li>' +
                  '<li><strong>Kingdom link</strong> — click to visit the parent kingdom\'s profile</li>' +
                  '<li><strong>Location</strong> — city and state/province</li>' +
                  '<li><strong>Monarch and Regent</strong> — the park\'s current elected leaders</li>' +
                  '<li><strong>Status badge</strong> — if the park is inactive, a badge will appear</li>' +
                '</ul>' +
                '<h3>Stats Cards</h3>' +
                '<p>Below the hero header, five summary cards give you a quick snapshot of the park:</p>' +
                '<ul>' +
                  '<li><strong>Next Park Day</strong> — the date of the next scheduled <em>in-person</em> meeting (it reads <strong>Park Day Today</strong> on the day itself). Online park days are left out of this card. When the park has a location on file, it also shows a forecast for that day.</li>' +
                  '<li><strong>Players, Last 6 Months</strong> — everyone who has signed in at this park in the past 6 months</li>' +
                  '<li><strong>Avg / Week</strong> — distinct players per week, averaged over the past 6 months (each player counts once per week)</li>' +
                  '<li><strong>Avg / Month</strong> — distinct players per month, averaged over the past 12 months. It is higher than Avg / Week because a month catches people who don\'t come every week.</li>' +
                  '<li><strong>Events</strong> — the number of upcoming events associated with this park</li>' +
                '</ul>' +
                '<p>Clicking the <strong>Next Park Day</strong>, <strong>Players</strong> or <strong>Events</strong> card jumps you to the matching tab (<strong>About</strong>, <strong>Players</strong> or <strong>Events</strong>).</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The Players card is not the same thing as the <strong>Active Players</strong> report. The report only counts players who meet your kingdom\'s attendance requirements, so its total is usually lower. Park officers also see a small filter on the average cards to count <strong>In-Person</strong>, <strong>Online</strong> or <strong>All</strong> sign-ins (see <a href="#help/attendance-reports" class="orkdoc-xref" data-doc="attendance-reports">Attendance Reports</a>).</blockquote>' +
                '<h3>The Tabs</h3>' +
                '<ul>' +
                  '<li><strong>About</strong> &mdash; description, directions and park days (see <a href="#help/park-schedule" class="orkdoc-xref" data-doc="park-schedule">Park Schedule &amp; Park Days</a>)</li>' +
                  '<li><strong>Events</strong> and <strong>Players</strong> &mdash; see <a href="#help/park-events-players" class="orkdoc-xref" data-doc="park-events-players">Park Events &amp; Players</a></li>' +
                  '<li><strong>Hall of Arms</strong> &mdash; player heraldry, shown when the park has any</li>' +
                  '<li><strong>Reports</strong> &mdash; park reports (some need you to be logged in)</li>' +
                  '<li><strong>Recommendations</strong> &mdash; award recommendations for the park; what you can see depends on your kingdom\'s settings</li>' +
                  '<li><strong>Admin Tasks</strong> &mdash; officers only</li>' +
                '</ul>' +
                '<h3>Sidebar</h3>' +
                '<p>The left sidebar shows:</p>' +
                '<ul>' +
                  '<li><strong>Officers</strong> — a full list of the park\'s current officers (Monarch, Regent, Prime Minister, etc.)</li>' +
                  '<li><strong>Map</strong> — if the park has a location on file, an embedded Google Map appears</li>' +
                  '<li><strong>Quick Links</strong> — <strong>Search Players</strong> (scoped to this park), <strong>Park Heraldry</strong> (when you are logged in), <strong>Companies &amp; Households</strong>, and the park\'s <strong>Website</strong> and <strong>Park Map</strong> when the park has set them</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Looking for the next meeting? Open the <strong>About</strong> tab for the full schedule and directions. If the card says <strong>Park Day Today</strong>, check the schedule for the time.</blockquote>'
            },
            {
              id: 'park-schedule',
              title: 'Park Schedule & Park Days',
              audience: 'player',
              related: ['park-events-players', 'kingdom-events', 'weather', 'managing-park'],
              body: '<h2>Park Schedule &amp; Park Days</h2>' +
                '<p>The <strong>About</strong> tab on a park profile shows the park\'s description, directions, and — most importantly — its <strong>schedule</strong> of recurring meetings (park days).</p>' +
                '<h3>Finding Your Park and Its Next Park Day</h3>' +
                '<ol>' +
                  '<li><strong>From your profile:</strong> if you have a home park, its name appears as a link in the breadcrumb at the top of your profile page. Click it.</li>' +
                  '<li><strong>By search:</strong> click the magnifying glass in the nav bar and type the park&rsquo;s name. Results are grouped, with Parks as one group (see <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a>).</li>' +
                  '<li><strong>By browsing:</strong> open your kingdom&rsquo;s page. Its Parks tab lists every park, and the Map tab shows where each one is (see <a href="#help/kingdom-parks-map" class="orkdoc-xref" data-doc="kingdom-parks-map">Kingdom Parks &amp; Map</a>). Each park&rsquo;s city and state are shown on its page. If you only know the city, not the park name, browse the Parks tab or the Map rather than relying on search: search is documented here by park name, and we have not confirmed that it matches city names.</li>' +
                '</ol>' +
                '<p>On the park page, the <strong>Next Park Day</strong> card near the top gives the date of the next in-person meeting, and the <strong>About</strong> tab has the full schedule and directions. For example, a card might read &ldquo;Every Sunday, 1:00 PM&rdquo; with &ldquo;Next: Sunday&rdquo; and the address under it.</p>' +
                '<h3>Seeing Only the Next Date, Not the Rule</h3>' +
                '<p>You do not have to work out a rule like &ldquo;every other Sunday&rdquo; yourself. The <strong>Next Park Day</strong> card and the <strong>Next</strong> line on each park day card show the actual upcoming date. The calendar on the park&rsquo;s <strong>Events</strong> tab shows each real date (switch <strong>Park Days</strong> on in the Show filters; it looks about 90 days ahead).</p>' +
                '<p>The ORK has no separate &ldquo;cancelled&rdquo; flag on a park day. If a park cancels or moves a single day, officers usually post a Calendar Item for that date. Check the Events tab with <strong>Calendar Items</strong> switched on, and when in doubt ask the park&rsquo;s officers (listed in the sidebar).</p>' +
                '<h3>Park Day Cards</h3>' +
                '<p>Each scheduled park day appears as a card displaying:</p>' +
                '<ul>' +
                  '<li><strong>Day and time</strong> — for example, "Every Saturday" at "2:00 PM"</li>' +
                  '<li><strong>Next</strong> — the date of the next meeting (shown as <strong>Today</strong> when it is today), with a weather forecast for in-person days when the park has a location on file</li>' +
                  '<li><strong>Purpose</strong> — the type of meeting, shown as a colored badge:' +
                    '<ul>' +
                      '<li><strong>Park Day</strong> — a standard meeting day for all activities</li>' +
                      '<li><strong>Fighter Practice</strong> — focused on combat and sparring</li>' +
                      '<li><strong>A&amp;S Day</strong> — focused on Arts and Sciences (crafting, garb-making, etc.)</li>' +
                      '<li><strong>Other</strong> — any other kind of regular meeting</li>' +
                    '</ul>' +
                  '</li>' +
                  '<li><strong>Location</strong> — the street address where the park meets</li>' +
                  '<li><strong>Map link</strong> — click to open directions in Google Maps</li>' +
                  '<li><strong>Online badge</strong> — if the park day is held online rather than in-person, an "Online" badge is shown instead of an address</li>' +
                  '<li><strong>Description</strong> — optional additional details about what happens at this meeting</li>' +
                '</ul>' +
                '<h3>Recurrence Types</h3>' +
                '<p>Park days can recur on different schedules:</p>' +
                '<ul>' +
                  '<li><strong>Weekly</strong> — meets the same day every week (e.g. "Every Saturday")</li>' +
                  '<li><strong>Every X Weeks</strong> — meets every 2, 3, or 4 weeks (e.g. "Every other Sunday" or "Every 3 weeks on Thursdays"). The <strong>Start Date</strong> of the first meeting sets the cadence.</li>' +
                  '<li><strong>Week of Month</strong> — meets on a specific weekday of the month (e.g. "Every 3rd Tuesday")</li>' +
                  '<li><strong>Monthly</strong> — meets on a specific date each month (e.g. "Monthly on the 15th")</li>' +
                '</ul>' +
                '<p>The calendar, the weather page\'s list of parks playing today, and park lists all follow every recurrence type, including every-X-weeks.</p>' +
                '<h3>Calendar View</h3>' +
                '<p>Park days also appear on the <strong>Events</strong> tab\'s calendar view, so you can see when the next meeting falls alongside other events. They are hidden at first: click the <strong>Park Days</strong> button in the <strong>Show</strong> filters to turn them on. Each purpose has its own color &mdash; green for Park Day, red for Fighter Practice, purple for A&amp;S Day and orange for Other &mdash; and online park days are labeled <strong>(Online)</strong>. The calendar looks about 90 days ahead.</p>' +
                '<h3>Online Park Days</h3>' +
                '<p>If your park meets online (a Discord hangout, an online A&amp;S night), the park officers mark that park day as <strong>Online / Virtual</strong>. Online park days never count as the <strong>Next Park Day</strong> on the park page, because that card is meant for in-person plans. When an officer enters attendance for a date that is an online park day, the <strong>Online?</strong> switch turns itself on (see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>).</p>' +
                '<h3>The Park Events Tab</h3>' +
                '<p>The park\'s <strong>Events</strong> tab has the same tools as the kingdom calendar: List, Calendar, and Map views; <strong>Show</strong> filters that include <strong>Calendar Items</strong>; RSVP buttons in the list; and a quick-look popup when you click an event on the calendar. Park officers can click <strong>Add Event</strong> to create an Amtgard Event or a Calendar Item for the park, including officer-only and locals-only items. See <a href="#help/kingdom-events" class="orkdoc-xref" data-doc="kingdom-events">Kingdom Events &amp; Calendar</a> for how Calendar Items work.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If a park day has an alternate location that differs from the park\'s main address, the card will show that specific address with its own map link.</blockquote>' +
                '<h3>For Officers: Changing a Park Day</h3>' +
                '<ul>' +
                  '<li><strong>Permanent change</strong> (new day, time or place for every future meeting): click the pencil on the park day card and edit it. If only the meeting place moved, choose <strong>Alternate Location</strong> and enter that address on the card. Leave the park&rsquo;s main address (<strong>Admin</strong> &gt; Park Details) for the park&rsquo;s own address; the card&rsquo;s alternate location applies only to that park day.</li>' +
                  '<li><strong>One week only</strong> (a different time, place or cancellation for a single date): leave the park day card alone and add a Calendar Item for that date from <strong>Add Event</strong> on the Events tab, so the regular schedule does not need to be changed back afterwards.</li>' +
                '</ul>' +
                '<p>See <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a> for the full steps, and for what deleting a park day does (attendance already recorded is untouched).</p>' +
                '<h3>Schedule Looks Wrong or Is Missing?</h3>' +
                '<p>If a park shows no park days, or the times are out of date, only the park\'s Monarch, Regent or Prime Minister can fix it (see <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>). Their names are in the <strong>Officers</strong> list in the sidebar, so you can find them and let them know.</p>'
            },
            {
              id: 'park-events-players',
              title: 'Park Events & Players',
              audience: 'player',
              related: ['park-schedule', 'rsvp-attendance', 'heraldry', 'events-overview'],
              body: '<h2>Park Events &amp; Players</h2>' +
                '<h3>Events Tab</h3>' +
                '<p>The <strong>Events</strong> tab shows all upcoming events associated with the park. You can view events in two ways:</p>' +
                '<ul>' +
                  '<li><strong>List view</strong> (default) — a sortable table showing event name, next date, and RSVP counts (Going and Interested)</li>' +
                  '<li><strong>Calendar view</strong> — a full monthly calendar with color-coded entries:' +
                    '<ul>' +
                      '<li>Green entries are <strong>park days</strong> (recurring meetings)</li>' +
                      '<li>Blue entries are <strong>regular events</strong> (campouts, tournaments, etc.)</li>' +
                      '<li>Red entries are <strong>fighter practices</strong></li>' +
                      '<li>Purple entries are <strong>A&amp;S days</strong></li>' +
                    '</ul>' +
                  '</li>' +
                '</ul>' +
                '<p>Use the <strong>Show</strong> filter buttons to switch <strong>Events</strong>, <strong>Calendar Items</strong> and <strong>Park Days</strong> on and off. Park Days start switched off, and the button only appears when the park has park days. Click any event in the list to go to its detail page.</p>' +
                '<h3>Players Tab</h3>' +
                '<p>The <strong>Players</strong> tab lists the park\'s members. Players are grouped into collapsible sections by the year of their most recent sign-in:</p>' +
                '<ul>' +
                  '<li>The current year (marked <strong>(current)</strong>) is open when you arrive, with older years below it</li>' +
                  '<li>A final group, <strong>No recorded sign-ins</strong>, holds members who have never signed in</li>' +
                '</ul>' +
                '<p>You can view players in two formats:</p>' +
                '<ul>' +
                  '<li><strong>Cards</strong> — visual cards showing the player\'s persona, avatar/heraldry, six-month sign-in count, last sign-in date, last class played, and any officer roles. If their latest sign-in was at a different park, the card also shows when they were last <em>here</em>.</li>' +
                  '<li><strong>List</strong> — a compact sortable table with the same information</li>' +
                '</ul>' +
                '<p>Use the <strong>Search all players</strong> box to find a specific player by persona (or by real name if you are allowed to see it). It searches every section at once. The <strong>Active only</strong> button hides members with no sign-ins in the past 6 months. Click any player to open their profile.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> This tab lists active players whose <em>home park</em> is this park. A visitor who signs in here from another park appears on their own park\'s list, not this one, and players who are marked inactive or suspended are not listed. The list is refreshed every few minutes, so a brand-new player may take a little while to show up.</blockquote>' +
                '<h3>Hall of Arms</h3>' +
                '<p>If players at the park have uploaded personal heraldry, a <strong>Hall of Arms</strong> tab will appear showing a gallery of player devices (coat of arms images). Click any device to visit that player\'s profile. You can search the gallery by name.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you are a member of this park and haven\'t uploaded your own heraldry yet, you\'ll see a prompt encouraging you to add one on your player profile (see <a href="#help/heraldry" class="orkdoc-xref" data-doc="heraldry">Heraldry &amp; Images</a>).</blockquote>'
            },
            {
              id: 'managing-park',
              officer: true,
              title: 'Managing Your Park',
              audience: 'officer',
              related: ['park-attendance', 'giving-awards', 'player-merge', 'park-schedule', 'player-admin', 'permissions'],
              body: '<h2>Managing Your Park</h2>' +
                '<p>If you are a park officer with the right permissions, you will see additional controls on the park profile. These features are only visible to authorized users. If a button described here is missing for you, it is a permission question, not a bug (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>).</p>' +
                '<h3>Do I Have Access? (Checklist)</h3>' +
                '<ol>' +
                  '<li><strong>Log in.</strong> None of the buttons show when you are logged out.</li>' +
                  '<li><strong>Open your park&rsquo;s page</strong> and look at the hero header at the top. If you have access you will see <strong>Enter Attendance</strong>, and if you have the higher create access also <strong>Enter Awards</strong> and <strong>Admin</strong>.</li>' +
                  '<li><strong>Look for the Admin Tasks tab</strong> beside About, Events and Players. Its Players, Park and Surveys links, and the pencil icon next to <strong>Officers</strong> in the sidebar, appear only with the higher create access.</li>' +
                  '<li><strong>Check you are listed.</strong> Your persona should appear in the Officers list as Monarch, Regent or Prime Minister.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>If you don&rsquo;t see these:</strong> first refresh the page and make sure you are logged in as the right account. If your name is not in the Officers list, ask your park&rsquo;s Monarch, Regent or Prime Minister to seat you (Edit Officers). If none of them can (the old Monarch has left or cannot be reached), ask a kingdom officer instead: they can open your park&rsquo;s page and use the same pencil there. Find them in the Officers card on your kingdom&rsquo;s page, or in the kingdom&rsquo;s Park Officer Directory report. An ORK administrator is the last resort. If you are in the list but still see no buttons, ask your kingdom&rsquo;s officers, or an ORK administrator, to check your permissions (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>). Champion and GMR seats do not carry park permissions by themselves.</blockquote>' +
                '<h3>Who Sees What</h3>' +
                '<p>Each park officer role comes with its own level of access:</p>' +
                '<ul>' +
                  '<li><strong>Monarch, Regent and Prime Minister</strong> get full park access: everything on this page, including attendance.</li>' +
                  '<li><strong>Champion and GMR</strong> do not get park editing access just from holding the office. Unless someone has given them extra permissions, they will not see the buttons below.</li>' +
                  '<li>Some controls need only <em>edit</em> access (<strong>Enter Attendance</strong>, sign-in links, the <strong>Admin Tasks</strong> tab). Others need the higher <em>create</em> access (<strong>Enter Awards</strong>, <strong>Admin</strong>, <strong>Create Player</strong>, the officer pencil, park day changes, heraldry and merging).</li>' +
                '</ul>' +
                '<h3>Admin Buttons</h3>' +
                '<p>Officers with park access will see these buttons in the hero header:</p>' +
                '<ul>' +
                  '<li><strong>Enter Attendance</strong> — opens the attendance modal (see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>)</li>' +
                  '<li><strong>Bonus Credits</strong> — grants class credits that are not attendance; shown to park editors and to managers of the park\'s kingdom (see <a href="#help/bonus-credits-managing" class="orkdoc-xref" data-doc="bonus-credits-managing">Managing Bonus Credits</a>)</li>' +
                  '<li><strong>Enter Awards</strong> — opens the award entry modal to grant awards or officer titles to players (see <a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>)</li>' +
                  '<li><strong>Admin</strong> — opens the park administration modal</li>' +
                '</ul>' +
                '<h3>Park Administration Modal</h3>' +
                '<p>The <strong>Admin</strong> button opens a window with three panels: <strong>Park Details</strong>, <strong>Dues Payment</strong> and <strong>Operations</strong>. <strong>Park Details</strong> lets you edit:</p>' +
                '<ul>' +
                  '<li><strong>Website URL</strong></li>' +
                  '<li><strong>Street Address</strong>, <strong>City</strong>, <strong>Province / State</strong> and <strong>Postal Code</strong></li>' +
                  '<li><strong>Map URL</strong> — a Google Maps link players can open for directions</li>' +
                  '<li><strong>Description</strong> — a text description of your park (optional, supports Markdown formatting)</li>' +
                  '<li><strong>Directions</strong> — how to find the park meeting location (optional, supports Markdown)</li>' +
                '</ul>' +
                '<p>Click <strong>Save Details</strong> when you are done. The save button is gray when there is nothing to save, turns green when you have changes, and reads <strong>Saved!</strong> for a moment once they are in. If you close the window or a panel with unsaved changes, it asks whether to <strong>Save</strong>, <strong>Discard</strong> or <strong>Keep editing</strong>. The park\'s name and abbreviation are not in this window; ask your kingdom officers if either needs to change.</p>' +
                '<h4>Markdown in Description and Directions</h4>' +
                '<p>Markdown is a simple way to format text by typing a few symbols. Click the <strong>?</strong> button next to the field for the built-in reference. The most useful ones:</p>' +
                '<ul>' +
                  '<li><code>**bold**</code> for <strong>bold</strong> and <code>*italic*</code> for <em>italic</em></li>' +
                  '<li><code>[link text](https://example.com)</code> for a link</li>' +
                  '<li><code>- item</code> on each line for a bullet list, or <code>1. item</code> for a numbered list</li>' +
                  '<li>A blank line starts a new paragraph, and a single new line becomes a line break</li>' +
                  '<li><code># Heading</code> for a large heading</li>' +
                '</ul>' +
                '<p>There is no live preview: save, then look at the About tab to see the result, and edit again if it is not right. You cannot break the page. Raw HTML you type is shown as plain text rather than run, and images are not shown in these fields. Use the camera icon for heraldry instead.</p>' +
                '<p><strong>Dues Payment</strong> sets how members are told to pay their dues (see <a href="#help/dues-payment-setup" class="orkdoc-xref" data-doc="dues-payment-setup">Setting Up Dues Payment</a>).</p>' +
                '<p>The last panel, <strong>Operations</strong>, holds <strong>Reset Waivers</strong>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> <strong>Reset Waivers</strong> clears all waiver records for this park and cannot be undone. Check with your Monarch before you use it.</blockquote>' +
                '<h3>Heraldry</h3>' +
                '<p>To change the park\'s heraldry image, click the <strong>camera icon</strong> on the heraldry image in the hero header. You can upload a new image file to replace the current one.</p>' +
                '<h3>Managing Officers</h3>' +
                '<ol>' +
                  '<li><strong>Pencil icon</strong> &mdash; Click it next to the Officers heading in the sidebar to open the <strong>Edit Officers</strong> window.</li>' +
                  '<li><strong>Pick the player</strong> &mdash; For each role (Monarch, Regent, Prime Minister, Champion, GMR), search for the player. Choosing someone for a role that is already filled replaces the current officer when you save, so there is no need to vacate first.</li>' +
                  '<li><strong>Save Officers</strong> &mdash; Click it to apply your changes. <strong>Vacate</strong> is different: it empties the role immediately.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Vacating a role right away ends that officer\'s access, including your own if it is your role. Do not vacate your own seat until the new officer is in place.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> After an election, update the officers list first and then check that the new Monarch, Regent and Prime Minister can see <strong>Enter Attendance</strong>. If a new officer cannot see it after they refresh the page, check that the seat was saved to their name.</blockquote>' +
                '<h3>After an Election (Checklist)</h3>' +
                '<p><strong>The rule:</strong> the officer pencil is shown only to people with the higher <em>create</em> access to the park. If you have only <em>edit</em> access (for example a Champion given extra permissions) you will not see the pencil, even though Enter Attendance works for you. The Monarch, Regent and Prime Minister all have create access, so they see it. Anyone with create access to the park can change the officer list, which means the park&rsquo;s Monarch, Regent and Prime Minister (kingdom-level officers with authority over the park can too). You do not need to ask an administrator for the new officers&rsquo; permissions: the Monarch, Regent and Prime Minister seats carry the park permissions with them, and saving a new name in a seat moves those permissions to the new holder and takes them away from the old one. Champion and GMR seats carry no permissions.</p>' +
                '<ol>' +
                  '<li>Click the pencil next to <strong>Officers</strong> and search for each new officer in their role. Do not vacate your own seat first.</li>' +
                  '<li>Click <strong>Save Officers</strong>. The old holder of each changed seat loses park access at that moment. The window has no date fields; the change takes effect when you save.</li>' +
                  '<li>Moving between seats (for example from Regent to Monarch) is two separate changes: put yourself in the Monarch seat, and then also change the Regent seat (pick the new Regent, or vacate it). Each seat carries its own permissions, so you keep park access as long as you still hold any one of the Monarch, Regent or Prime Minister seats; replacing you in the Regent seat only removes the access that seat gave, not the Monarch seat&rsquo;s. If you want to be safe, seat the new Monarch first and fill the Regent seat afterwards, and then run the access checklist.</li>' +
                  '<li>Ask each new officer to refresh the park page and run the <em>Do I Have Access?</em> checklist above.</li>' +
                  '<li>If an officer who needs extra permissions (for example a Champion who helps with attendance) cannot see a button, a park admin can open <strong>Roles &amp; Permissions</strong> in the Admin Tasks tab (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>).</li>' +
                '</ol>' +
                '<p>Changing an officer seat does not add or edit anything in either person&rsquo;s award history. The change is kept in the ORK&rsquo;s internal change log for administrators. If your kingdom records officer terms as awards, enter those separately with <strong>Enter Awards</strong> (see <a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>).</p>' +
                '<h3>What Can Be Undone?</h3>' +
                '<ul>' +
                  '<li><strong>Vacate</strong> an officer: you can seat the same person (or anyone else) again with the pencil, which restores the access of the seat. Nothing in anyone&rsquo;s history is lost.</li>' +
                  '<li><strong>Delete</strong> a park day: it cannot be undone, but you can add the park day again. Deleting a park day removes only the schedule card. Attendance already recorded stays exactly as it was.</li>' +
                  '<li><strong>Reset Waivers</strong> cannot be undone (see the warning above).</li>' +
                '</ul>' +
                '<h3>Managing Park Days</h3>' +
                '<ol>' +
                  '<li><strong>Add Park Day</strong> &mdash; On the <strong>About</strong> tab, click it to create a new recurring meeting. To change an existing one, click the pencil icon on its park day card instead; you can edit or delete it from there.</li>' +
                  '<li><strong>Set the details</strong> &mdash; Pick the <strong>Purpose</strong> (Park Day, Fighter Practice, A&amp;S Day or Other) and the <strong>Recurrence</strong> (Weekly, Every X Weeks, Week of Month or Monthly), then the day, time and location. Choose <strong>Alternate Location</strong> if it differs from the park\'s main address, or <strong>Online / Virtual</strong> if it meets online. For Every X Weeks, the <strong>Start Date</strong> is the first meeting and sets the cadence.</li>' +
                  '<li><strong>Save</strong> &mdash; The park day appears on the About tab and the park calendar (see <a href="#help/park-schedule" class="orkdoc-xref" data-doc="park-schedule">Park Schedule &amp; Park Days</a>).</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Marking a park day <strong>Online / Virtual</strong> matters beyond looks. The Enter Attendance window turns its <strong>Online?</strong> switch on by itself for those dates, and the park\'s Next Park Day card skips them.</blockquote>' +
                '<h3>Managing Players</h3>' +
                '<p>Park admins have player tools on the <strong>Players</strong> tab (the gear button next to the tab\'s search box) and in the <strong>Admin Tasks</strong> tab. In the Players <strong>List</strong> view you can click a column header to sort, and the search box finds a player in every year group at once. The shared <strong>Show</strong> menu and <strong>CSV</strong> button are not on this list; they are on the park&rsquo;s <strong>Recommendations</strong> table (see <a href="#help/working-with-tables" class="orkdoc-xref" data-doc="working-with-tables">Working with Tables</a>), and attendance can be exported from the reports (see <a href="#help/attendance-reports" class="orkdoc-xref" data-doc="attendance-reports">Attendance Reports</a>).</p>' +
                '<ul>' +
                  '<li><strong>Create Player</strong> — create a new player record in this park (see below)</li>' +
                  '<li><strong>Move Player</strong> — transfer a player to a different park</li>' +
                  '<li><strong>Merge Players</strong> — combine duplicate player records into one (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>). From a park you can merge two players who both belong to this park; merges across parks or kingdoms are done from the kingdom page.</li>' +
                '</ul>' +
                '<h3>Creating a Player</h3>' +
                '<p>Before creating anyone, search for them first (use the <strong>Global</strong> scope in the attendance window) so you do not make a duplicate. Someone who played at another park or years ago may already have a record.</p>' +
                '<ol>' +
                  '<li><strong>Create Player</strong> &mdash; Click it on the Players tab (or under <strong>Players</strong> in the Admin Tasks tab).</li>' +
                  '<li><strong>Persona</strong> and <strong>Username</strong> &mdash; These are required. The username needs at least 4 characters and the window checks it as you type.</li>' +
                  '<li><strong>Optional details</strong> &mdash; First Name, Last Name, Email and Password are optional, and so is <strong>How did you find us?</strong>: ask the new player and pick their answer, or leave it on <strong>Not asked</strong>. You can mark <strong>Restrict Mundane Name Visibility</strong> for players who want their real name kept private, and set <strong>Waivered</strong> (with the waiver file) if you already hold their waiver.</li>' +
                  '<li><strong>Create Player</strong> &mdash; Click it in the window\'s footer. The player is created, but no attendance is recorded yet; add that in <strong>Enter Attendance</strong>.</li>' +
                '</ol>' +
                '<p>For brand-new players who are standing right there, the <strong>Self Registration</strong> button in the same window\'s footer is usually faster. It shows a QR code the player scans on their own phone to create their own account; see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a> for how it works.</p>' +
                '<h3>Admin Tasks Tab</h3>' +
                '<p>Officers will see an <strong>Admin Tasks</strong> tab. For park admins it groups links for <strong>Players</strong> (Create, Move and Merge Players, plus the Suspensions list), <strong>Park</strong> (Roles &amp; Permissions), <strong>Surveys</strong> (Manage Surveys), and, when you can issue them, <strong>Scrolls</strong>. It also holds the Court Planner for officers who can run courts (see <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>).</p>'
            },
            {
              id: 'dues-payment-setup',
              title: 'Setting Up Dues Payment',
              audience: 'officer',
              since: '3.5.9',
              related: ['waivers-dues', 'managing-park', 'park-pm-quickstart'],
              body: '<h2>Setting Up Dues Payment</h2>' +
                '<p>Your park can tell its members how to pay dues. Members then get a <strong>Pay dues</strong> button on their own profile&rsquo;s Dues card and in the reminder they see when dues are ending or have lapsed. The ORK never handles the money. It shows your instructions and links to the payment service you already use.</p>' +
                '<h3>Who Can Set It Up</h3>' +
                '<p>Anyone who can open your park&rsquo;s <strong>Admin</strong> window, normally the Monarch, Regent and Prime Minister (see <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>). The setting is for one park at a time and reaches players whose home park is yours.</p>' +
                '<h3>Turning It On</h3>' +
                '<ol>' +
                '<li>On your park&rsquo;s page, click <strong>Admin</strong> and open the <strong>Dues Payment</strong> panel.</li>' +
                '<li>Choose a <strong>Payment method</strong> (see the table below).</li>' +
                '<li>Enter the payment link, handle, email or phone number it asks for. Click <strong>Test link</strong> to check that a link opens the right page.</li>' +
                '<li>Write your <strong>Instructions</strong>: how much, for how long, and what to put in the payment note. Up to 2,000 characters of plain text; web links become clickable.</li>' +
                '<li>Check <strong>Members will see (preview)</strong>, then click <strong>Save Dues Payment</strong>.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Ask members to put their persona and the word &ldquo;dues&rdquo; in the payment note, so you know whose dues to record.</blockquote>' +
                '<h3>Payment Methods</h3>' +
                '<table><thead><tr><th>Method</th><th>What you enter</th><th>What members get</th></tr></thead><tbody>' +
                '<tr><td><strong>PayPal</strong></td><td>A PayPal.Me link, another PayPal payment link, or your handle</td><td><strong>Pay via PayPal</strong></td></tr>' +
                '<tr><td><strong>Zelle</strong></td><td>An email address or phone number</td><td>A button that copies it, because Zelle has no payment link</td></tr>' +
                '<tr><td><strong>Cash App</strong></td><td>Your $cashtag or cash.app link</td><td><strong>Pay via Cash App</strong></td></tr>' +
                '<tr><td><strong>Venmo</strong></td><td>Your @username or venmo.com link</td><td><strong>Pay via Venmo</strong></td></tr>' +
                '<tr><td><strong>Other website</strong></td><td>The full https:// link to your payment page</td><td><strong>Open Dues Payment Site</strong>, with the address shown below it</td></tr>' +
                '<tr><td><strong>Prime Minister</strong></td><td>Nothing, for parks that collect in person</td><td>A <strong>How to renew</strong> button that names your Prime Minister and links to their profile</td></tr>' +
                '<tr><td><strong>Off</strong></td><td>Nothing</td><td>No button. The reminder says to see your Prime Minister.</td></tr>' +
                '</tbody></table>' +
                '<p>PayPal, Cash App and Venmo links must go to that service&rsquo;s own site. If you switch to <strong>Off</strong> or <strong>Prime Minister</strong>, your link is kept for when you switch back.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Every member of your park can see the link, email or phone number you enter. Use a park account rather than someone&rsquo;s personal one where you can, and check this setting whenever officers change so that dues do not go to the last Prime Minister.</blockquote>' +
                '<h3>When a Payment Arrives</h3>' +
                '<p>The ORK does not know that someone has paid. When the money reaches your account, record it yourself with the pencil on the player&rsquo;s <strong>Dues</strong> card (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>). Until you do, the member still shows as unpaid.</p>' +
                '<h3>Is It Being Used?</h3>' +
                '<p>For online methods, the bottom of the panel shows the last 90 days:</p>' +
                '<ul>' +
                '<li><strong>Viewed instructions</strong> &mdash; how many times members opened the window.</li>' +
                '<li><strong>Pressed the payment button</strong> &mdash; how many members pressed it, and how many times.</li>' +
                '<li><strong>Paid within 7 days</strong> &mdash; how many of them had a dues entry recorded within a week of pressing it. Record payments promptly or this will read low.</li>' +
                '<li><strong>Still within the 7-day window</strong> &mdash; members who pressed it recently and have no entry yet.</li>' +
                '</ul>' +
                '<p>These are totals only. The panel does not show who pressed the button.</p>'
            },
            {
              id: 'park-attendance',
              officer: true,
              title: 'Recording Park Attendance',
              audience: 'officer',
              related: ['event-signin-links', 'how-attendance-works', 'attendance-reports', 'managing-park', 'amtgard-classes', 'rsvp-attendance'],
              body: '<h2>Recording Park Attendance</h2>' +
                '<p>Park officers use the <strong>Enter Attendance</strong> button to record who attended a park day. This is one of the most important features in the ORK, as attendance records build every player\'s class credits and decide who counts as an active player (see <a href="#help/how-attendance-works" class="orkdoc-xref" data-doc="how-attendance-works">How Attendance Works</a>).</p>' +
                '<p>You need <strong>edit</strong> access to the park to see the button. By default that means the park\'s Monarch, Regent and Prime Minister (see <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>). The window works on a phone, so you can enter attendance right at the park day.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>In a hurry on park day?</strong> Jump to <strong>Before You Start</strong>, then <strong>Adding Players via Search</strong>. Player missing from search? See <strong>Brand-New Players</strong> and <strong>Visitors from Other Parks and Kingdoms</strong>. On a weak signal, see <strong>When Entries Are Saved (Low Signal)</strong>. Entered the wrong thing? See <strong>Fixing Mistakes</strong> and <strong>Troubleshooting</strong>. A short start-to-finish routine is in <a href="#help/park-pm-quickstart" class="orkdoc-xref" data-doc="park-pm-quickstart">Park Prime Minister Quick Start</a>.</blockquote>' +
                '<h3>Who Can Do What</h3>' +
                '<p>A <strong>park officer</strong> is anyone listed in the Officers box on the park page (Monarch, Regent, Prime Minister, Champion, GMR). A <strong>park admin</strong> is the shorthand this help library uses for an officer whose seat carries park permissions: the Monarch, Regent and Prime Minister. Champion and GMR do not get park permissions from the seat alone.</p>' +
                '<ul>' +
                  '<li><strong>Enter Attendance</strong>, including the <strong>Recent Park Attendees</strong> and <strong>Sign-in Link</strong> tabs: needs edit access to the park. A Prime Minister has it, so the Sign-in Link tab is there for you.</li>' +
                  '<li><strong>Create Player</strong> and <strong>Self Registration</strong>, the officer pencil, and park-day changes: need the higher create access, which the Monarch, Regent and Prime Minister also have.</li>' +
                '</ul>' +
                '<p>Not sure you have access? See the checklist in <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>.</p>' +
                '<h3>Before You Start</h3>' +
                '<ol>' +
                  '<li><strong>Check the date</strong> shown at the top of the window. It starts as today.</li>' +
                  '<li><strong>Check the Online? switch</strong> next to the date. Everything you add while it is on is recorded as online.</li>' +
                  '<li><strong>Is it a park day or an event?</strong> If an event is happening on that date at your park, the window shows a notice offering a <strong>Go To Event</strong> button. Event attendance gives better reporting (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>).</li>' +
                '</ol>' +
                '<h3>Opening the Attendance Modal</h3>' +
                '<p>Click <strong>Enter Attendance</strong> in the park hero header. The attendance modal opens with today\'s date selected. To enter attendance for a different date, click the date button at the top to open a calendar picker, then click the day (or <strong>Today</strong> to come back). The list at the bottom reloads to show what is already saved for the date you picked.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The window uses the date on <em>your</em> device as &ldquo;today.&rdquo; If you enter attendance late at night, or the morning after, check that the date is the park day and not the day you are typing.</blockquote>' +
                '<h3>Adding Players via Search</h3>' +
                '<p>The <strong>Search</strong> tab is the default view. To add a player:</p>' +
                '<ol>' +
                  '<li>Start typing the player\'s persona name in the <strong>Player</strong> field (at least 2 letters). An autocomplete dropdown will appear with matching results, with each name followed by their kingdom and park.</li>' +
                  '<li>Select the correct player from the dropdown. If they have played before, their <strong>Class</strong> fills in with the last class they played; change it if needed.</li>' +
                  '<li>Choose a <strong>Class</strong> from the dropdown, if it is not already filled in. The list is the full set of Amtgard classes; see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a> for what each one means. If you are not sure what someone played, ask them. If they are not fighting and not in class garb, <strong>Color</strong> or <strong>Peasant</strong> are the usual choices.</li>' +
                  '<li>Set the <strong>Credits</strong> (defaults to 1, or to whatever you used last, because the window remembers it on your device).</li>' +
                  '<li>Click <strong>Add</strong> to record the entry. The player appears in the Attendance list at the bottom only once the ORK has saved it.</li>' +
                '</ol>' +
                '<p>You can narrow the player search using the scope buttons:</p>' +
                '<ul>' +
                  '<li><strong>Park</strong> — searches only players who belong to this park</li>' +
                  '<li><strong>Kingdom</strong> — searches across all parks in the kingdom</li>' +
                  '<li><strong>Global</strong> — searches all players in the ORK, and also accepts a <strong>KD:PK</strong> abbreviation in the search</li>' +
                '</ul>' +
                '<p>The scope buttons only change <em>who the search looks through</em>. They never move a player or change where the attendance is recorded, so Global is not dangerous. Start with <strong>Park</strong> for your regulars (shortest list, fewest look-alike names). Use <strong>Kingdom</strong> for a player from a neighboring park. Use <strong>Global</strong> for visitors from other kingdoms and before creating a new player, so you do not make a duplicate.</p>' +
                '<p>In the dropdown, players who are <strong>inactive</strong> are listed last with an <em>inactive</em> tag, and players who are suspended are marked with a ban icon. Players already entered for the date you are working on are left out of the list, so you cannot add the same person twice by accident.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Adding attendance for an <strong>inactive</strong> player reactivates their profile. The window asks you to confirm first. Make sure you picked the right person before you say yes.</blockquote>' +
                '<h3>Quick Entry via Recent Attendees</h3>' +
                '<p>Click the <strong>Recent Park Attendees</strong> tab to see players who have signed in at this park in the last 90 days, listed alphabetically. Each row has the class from their last visit already filled in and credits set to 1; change either on the row if needed. Then click the <strong>+</strong> button next to each player who came. The button turns into a check mark and the player moves into the Attendance list. This is the fastest way to enter a regular park day, especially on a phone.</p>' +
                '<p>Players already entered for that date show as done. Only people who have signed in at this park in the last 90 days are listed, so a returning player or a visitor will not appear here; use the <strong>Search</strong> tab for them.</p>' +
                '<h3>When Entries Are Saved (Low Signal)</h3>' +
                '<p>Each entry is saved the moment you tap <strong>Add</strong> (or the <strong>+</strong> button on a Recent Park Attendees row). <strong>Done</strong> only closes the window; it does not save anything extra. A player is in the Attendance list at the bottom only once the ORK has stored the entry, and the running count goes up with each one.</p>' +
                '<p>If your phone loses its connection, a banner at the bottom of the page reads &ldquo;You&rsquo;re currently offline &mdash; changes may not save until your connection is restored.&rdquo; Entries tapped while offline are not queued, so do not assume they went through. A red message such as &ldquo;Request failed. Please try again.&rdquo; also means the entry did not save.</p>' +
                '<p>A mobile checklist for a weak-signal park day:</p>' +
                '<ol>' +
                  '<li>Before you start, check the date and the <strong>Online?</strong> switch.</li>' +
                  '<li>Add players one at a time and watch each one land in the Attendance list. If it does not appear, add it again; the window hides players already entered, so a double entry is not possible.</li>' +
                  '<li>If you have no signal at all, write the names, classes and credits on paper and enter them later from home. Pick the park day&rsquo;s date with the date button; entries for earlier dates are fine.</li>' +
                  '<li>Before closing, compare the count at the bottom with your sign-in sheet. You can also reopen <strong>Enter Attendance</strong> on that date later to confirm everything saved.</li>' +
                '</ol>' +
                '<h3>Viewing and Correcting Entered Attendance</h3>' +
                '<p>As you add players, they appear in the <strong>Attendance</strong> section at the bottom of the modal with a running count. The list also shows anything already saved for that date, including entries from sign-in links or other officers. Each row has two buttons:</p>' +
                '<ul>' +
                  '<li><strong>Pencil (Edit)</strong> — change the class, the credits, or the <strong>Online</strong> setting on that entry, then save. It does not change the date or the player.</li>' +
                  '<li><strong>X (Remove)</strong> — deletes the entry right away. There is no &ldquo;are you sure&rdquo; step, so check the row before you click.</li>' +
                '</ul>' +
                '<p>When you\'re finished, click <strong>Done</strong> to close the window.</p>' +
                '<h3>Letting Players Sign Themselves In</h3>' +
                '<p>Park officers also see a <strong>Sign-in Link</strong> tab in the attendance modal. Players sign themselves in on their own phones, which saves you typing a whole crowd:</p>' +
                '<ol>' +
                  '<li><strong>Sign-in Link</strong> &mdash; Open this tab in the attendance modal.</li>' +
                  '<li><strong>Duration (hrs)</strong> and <strong>Credits</strong> &mdash; Set how long the link stays open (1 to 120 hours; it starts at 3) and how many credits each sign-in earns (up to 10; it starts at 1).</li>' +
                  '<li><strong>Online?</strong> &mdash; Park links start with this switch on, with a reminder: &ldquo;Not for an online event? Disable this.&rdquo; Turn it off for an in-person park day.</li>' +
                  '<li><strong>Generate</strong> &mdash; Click it, then use <strong>QR</strong> to show the code for players to scan, or <strong>Copy</strong> to paste the link into a group chat. Players log in, pick their class and sign in.</li>' +
                '</ol>' +
                '<p>The tab also lists your <strong>Active Links</strong>. Click <strong>Revoke</strong> on a link to shut it off early, for example if the QR code was posted somewhere it should not have been. Players who sign in this way show up in your Attendance list; you can edit or remove them like any other entry.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Park sign-in links start with <strong>Online?</strong> switched <em>on</em>. If you forget to turn it off for an in-person day, everyone who signs in is recorded as online. Their credits, class levels and active status are unaffected, but your park report shows them in the <strong>Online</strong> column instead of <strong>In-Person</strong>, and kingdoms that count only in-person attendance for voting will leave them out of Voting Eligibility. To fix it, <strong>Revoke</strong> the link and generate a new one with the switch off, then open each wrongly marked entry (pencil) and switch <strong>Online</strong> off. Entries are corrected one at a time.</blockquote>' +
                '<h4>What Players See</h4>' +
                '<p>Players who are not logged in are asked to log in first, then choose a class. A player who is already signed in for that day (because you entered them, or they scanned twice) gets a page that lets them <em>change their class</em> without earning a second credit.</p>' +
                '<h3>Brand-New Players</h3>' +
                '<p><strong>Search first.</strong> Before creating anyone, search for them with the <strong>Global</strong> scope (see Adding Players via Search above); someone who played at another park or years ago may already have a record, and a second record splits their credits. The full checklist, including what to do if something goes wrong, is in <a href="#help/park-new-players" class="orkdoc-xref" data-doc="park-new-players">Getting a New Player Started</a>. You can follow this section alone for the Self Registration route, but that article also covers the Create Player route (when you are entering the details for them).</p>' +
                '<p>Someone who has never had an ORK account can create their own. Park admins (Monarch, Regent, Prime Minister) can do this from the <strong>Players</strong> tab:</p>' +
                '<ol>' +
                  '<li><strong>Create Player</strong> &mdash; Click it on the Players tab.</li>' +
                  '<li><strong>Self Registration</strong> &mdash; Click this button in the footer of the window. A QR code appears with a countdown timer.</li>' +
                  '<li><strong>Scan</strong> &mdash; The new player scans it with their phone and fills in <strong>Persona</strong>, <strong>Email</strong>, <strong>Username</strong> (at least 4 characters) and <strong>Password</strong> (at least 8 characters). First Name, Last Name and <strong>How did you find us?</strong> are optional.</li>' +
                  '<li><strong>Done</strong> &mdash; They are signed in and added to your park, and the ORK gives them one <strong>Color</strong> credit for today so they show up as active. You can change that class later.</li>' +
                '</ol>' +
                '<p><strong>Color</strong> is the class used for a player who is not fighting in a class; the ORK uses it as a neutral starting credit for a newcomer who has not picked a class yet. Changing it is optional: leave it if it is fine, or use the pencil on their row in the Attendance list if they played a real class (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>).</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> A self-registration code lasts <strong>15 minutes</strong> and works for <strong>one new player</strong>. The window does not tell you when a code has been used, so for the next newcomer close it and click <strong>Self Registration</strong> again to get a fresh code (when the timer runs out, a <strong>Regenerate</strong> button appears too). Do not post or send the code; it is meant for in-person signup only. If a player already has an account, the page tells them they are already registered, and an email address that is already in the ORK is refused, so search for that player instead.</blockquote>' +
                '<p>See <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a> for the event version of sign-in links.</p>' +
                '<h3>Visitors from Other Parks and Kingdoms</h3>' +
                '<p>Visitors keep their home park. To enter one, search with the <strong>Kingdom</strong> or <strong>Global</strong> scope, pick them, and add them as usual. The attendance is recorded at <em>your</em> park, and your park\'s attendance page lists their home kingdom and home park next to the entry. They can also use a sign-in link. A visitor who has never had a record should create an account through Self Registration, which joins them to your park; if they really belong to another park, a park admin can use <strong>Move Player</strong> afterwards.</p>' +
                '<ul>' +
                  '<li><strong>Search with Global.</strong> Use <strong>Global</strong> for anyone from outside your kingdom (and <strong>Kingdom</strong> for a neighboring park). Global only widens the search.</li>' +
                  '<li><strong>Never use Move Player for a visit.</strong> Move Player changes a player\'s home park. Visiting does not.</li>' +
                  '<li><strong>Whose attendance is it?</strong> The sign-in belongs to <em>your</em> park (it counts in your park\'s attendance reports) and the credit counts toward the visitor\'s own class levels. Their home park stays the same.</li>' +
                  '<li><strong>In the reports.</strong> Your park\'s attendance report counts visitors as unique players and sign-ins like anyone else, and the day\'s attendance page shows each person\'s home kingdom and park so you can tell who is visiting.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Looking for sort, Show, Search or CSV?</strong> The Attendance list inside <strong>Enter Attendance</strong> is a working list for today&rsquo;s entries, not one of the shared table toolbars (see <a href="#help/working-with-tables" class="orkdoc-xref" data-doc="working-with-tables">Working with Tables</a> for those). For a sortable, searchable table you can export to CSV, use the park&rsquo;s <strong>Recommendations</strong> table, or an attendance report (see <a href="#help/attendance-reports" class="orkdoc-xref" data-doc="attendance-reports">Attendance Reports</a>).</blockquote>' +
                '<h3>Fixing Mistakes</h3>' +
                '<p>Old entries live in three places: the Attendance list in <strong>Enter Attendance</strong> (pick the date with the date button), the day pages under the park&rsquo;s <strong>Reports</strong> tab, and each player&rsquo;s own <strong>Attendance</strong> tab. Class levels are worked out from a player&rsquo;s total credits whenever they are viewed, so editing, or removing and re-adding, an entry never harms anyone&rsquo;s levels: they simply follow the corrected records. You only need delete-and-re-add when the window&rsquo;s pencil cannot do the job, such as changing the player.</p>' +
                '<ul>' +
                  '<li><strong>Wrong class or credits.</strong> Click the pencil on the row in the Attendance list and save.</li>' +
                  '<li><strong>Entered twice or entered by mistake.</strong> Click the <strong>X</strong> on the extra row.</li>' +
                  '<li><strong>Wrong date.</strong> The window\'s pencil cannot change the date. Either remove the entry and add it again under the right date, or open the player\'s profile, go to its <strong>Attendance</strong> tab and click the pencil there. That window has a <strong>Date</strong> field, plus class, credits and <strong>Online?</strong>. (The profile pencil appears for park attendance of a park you can edit.)</li>' +
                  '<li><strong>Wrong online setting.</strong> Use the pencil and switch <strong>Online</strong> on or off.</li>' +
                  '<li><strong>A whole day entered on the wrong date.</strong> Open the park\'s Reports tab, choose an <strong>Attendance</strong> report, and click that date to open the day\'s attendance page. It has a pencil (class and credits) and an <strong>X</strong> to remove on each row, plus <strong>Previous</strong> and <strong>Next</strong> buttons to move between park days.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The edit windows accept up to 4 credits per entry. Sign-in links can award up to 10.</blockquote>' +
                '<h3>Troubleshooting</h3>' +
                '<ul>' +
                  '<li><strong>The player isn\'t in the search.</strong> Type at least 2 letters and try a shorter piece of the name. Switch the scope to <strong>Kingdom</strong> or <strong>Global</strong>. Remember that players already entered for the date are hidden on purpose. Inactive players sit at the bottom of the list with an <em>inactive</em> tag. If they truly have no record, create one (see above).</li>' +
                  '<li><strong>I can\'t add someone, and the message says the player is a Legend.</strong> Players marked as Legends (In Memoriam) cannot be given new attendance. The message reads &ldquo;This player is a Legend and can no longer be changed this way.&rdquo;</li>' +
                  '<li><strong>I don\'t see Enter Attendance.</strong> Your account needs edit access to this park. Check the park\'s Officers list in the sidebar and ask a Monarch, Regent or Prime Minister to check your permissions.</li>' +
                  '<li><strong>My phone lost signal.</strong> A row only appears in the Attendance list after the ORK has saved it. If you see a red message such as &ldquo;Request failed. Please try again.&rdquo; the entry did <em>not</em> save; try again once you have signal. Before you close the window, make sure everyone you entered is in the list.</li>' +
                  '<li><strong>Someone I entered doesn\'t show on the Players tab.</strong> That tab lists active players whose home park is yours, and it refreshes every few minutes (see <a href="#help/park-events-players" class="orkdoc-xref" data-doc="park-events-players">Park Events &amp; Players</a>).</li>' +
                '</ul>' +
                '<h3>Reports Tab</h3>' +
                '<p>The park\'s <strong>Reports</strong> tab has an <strong>Attendance</strong> group with links for the <strong>Past Week</strong>, <strong>Past Month</strong>, <strong>Past 3 Months</strong>, <strong>Past 6 Months</strong>, <strong>Past 12 Months</strong> and <strong>All Time</strong>, plus <strong>Event Attendance</strong>. It also has player lists such as the Player Roster, Active Players and Inactive Players. Some reports require you to be logged in. See <a href="#help/attendance-reports" class="orkdoc-xref" data-doc="attendance-reports">Attendance Reports</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Always double-check the date at the top of the attendance modal before entering records, especially if you\'re entering attendance after the fact. A quick final check: open the window one more time, and make sure the count at the bottom matches your sign-in sheet.</blockquote>'
            },
            {
              id: 'park-pm-quickstart',
              officer: true,
              title: 'Park Prime Minister Quick Start',
              audience: 'officer',
              related: ['park-attendance', 'park-new-players', 'managing-park', 'waivers-dues', 'attendance-reports', 'park-activity'],
              body: '<h2>Park Prime Minister Quick Start</h2>' +
                '<p>The Prime Minister usually keeps the park&rsquo;s attendance. This page is your regular park day from start to finish, with links to the detailed articles.</p>' +
                '<h3>Once: Check You Have Access</h3>' +
                '<p>Log in and open your park&rsquo;s page. You should see <strong>Enter Attendance</strong> in the header and an <strong>Admin Tasks</strong> tab. If not, see the <em>If you don&rsquo;t see these</em> note in <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>. A brand-new PM whose park has nobody left to seat them should ask a kingdom officer to seat them from your park&rsquo;s page; the steps and who to contact are in <em>Taking Over an Office</em> in <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Which guide is mine?</strong> This one is for a park PM and covers your park day. The <a href="#help/prime-minister-guide" class="orkdoc-xref" data-doc="prime-minister-guide">Prime Minister Quick Guide</a> (Reports section) is the broader checklist for park and kingdom PMs: monthly counts, elections, surveys and credits.</blockquote>' +
                '<h3>Every Park Day</h3>' +
                '<ol>' +
                  '<li><strong>Open Enter Attendance</strong> and check the date and the <strong>Online?</strong> switch (it should be off for an in-person day).</li>' +
                  '<li><strong>Optional: Sign-in Link tab.</strong> Generate a link with <strong>Online?</strong> off and show the <strong>QR</strong> so players sign themselves in.</li>' +
                  '<li><strong>Add regulars</strong> from the <strong>Recent Park Attendees</strong> tab with the <strong>+</strong> button.</li>' +
                  '<li><strong>Add everyone else</strong> from the <strong>Search</strong> tab: Park scope for locals, Global for visitors. Pick the class and credits, then <strong>Add</strong>.</li>' +
                  '<li><strong>Brand-new player?</strong> Search Global first. If they truly have no record, use Create Player and Self Registration (see <a href="#help/park-new-players" class="orkdoc-xref" data-doc="park-new-players">Getting a New Player Started</a>).</li>' +
                  '<li><strong>Check the count</strong> at the bottom against your sign-in sheet, then click <strong>Done</strong>.</li>' +
                '</ol>' +
                '<p>Details and mistake fixes: <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>.</p>' +
                '<h3>As Needed</h3>' +
                '<ul>' +
                  '<li><strong>Dues and waivers:</strong> see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>.</li>' +
                  '<li><strong>Monthly review:</strong> open the park&rsquo;s <strong>Reports</strong> tab, pick the Past Month attendance report, and compare it with your records (see <a href="#help/attendance-reports" class="orkdoc-xref" data-doc="attendance-reports">Attendance Reports</a> and <a href="#help/park-activity" class="orkdoc-xref" data-doc="park-activity">Park Activity Report</a>).</li>' +
                  '<li><strong>Fix a mistake:</strong> the Fixing Mistakes section of <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>.</li>' +
                '</ul>'
            },
            {
              id: 'park-new-players',
              officer: true,
              title: 'Getting a New Player Started',
              audience: 'officer',
              related: ['park-attendance', 'managing-park', 'logging-in', 'amtgard-classes', 'player-merge'],
              body: '<h2>Getting a New Player Started</h2>' +
                '<p>A newcomer at your park day needs three things in the ORK: an account, a first attendance credit, and a way to sign in next time. This checklist covers it for park officers (Monarch, Regent, Prime Minister).</p>' +
                '<h3>Step 1: Check They Aren\'t Already in the ORK</h3>' +
                '<ol>' +
                  '<li>Click <strong>Enter Attendance</strong> and search for their persona (at least 2 letters) with the <strong>Global</strong> scope.</li>' +
                  '<li>Try a shorter spelling, and ask whether they played under another name, at another park, or years ago. Inactive players are listed last with an <em>inactive</em> tag, and adding attendance reactivates them.</li>' +
                  '<li>If you find them, add them as usual. You are done.</li>' +
                '</ol>' +
                '<h3>Step 2: Create Their Account</h3>' +
                '<p>Pick one of two ways:</p>' +
                '<ul>' +
                  '<li><strong>Self Registration (best when they have their phone).</strong> On the <strong>Players</strong> tab click <strong>Create Player</strong>, then <strong>Self Registration</strong>, and let them scan the code. They choose their own username and password, and the ORK adds them to your park with a first <strong>Color</strong> credit for today. The code works for one player and for 15 minutes.</li>' +
                  '<li><strong>Create Player (when you are entering it for them).</strong> Fill in <strong>Persona</strong> and <strong>Username</strong> (at least 4 characters). Email, names, a password and <strong>How did you find us?</strong> are optional. Create Player does <em>not</em> record attendance, so add them in <strong>Enter Attendance</strong> afterwards.</li>' +
                '</ul>' +
                '<p>Both forms ask <strong>How did you find us?</strong> It never blocks the account from being created, but an answer given now is the most useful one for the <a href="#help/player-recruitment" class="orkdoc-xref" data-doc="player-recruitment">Player Recruitment</a> report. If you skip it, the player or an officer can add it later in Update Account (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>).</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Creating a second record for someone who already has one splits their credits and awards across two profiles. Search first. If it does happen, a park admin can combine them later (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>).</blockquote>' +
                '<h3>Step 3: Record Their Attendance</h3>' +
                '<p>If they used Self Registration they already have today\'s credit. If you want it under a different class, open <strong>Enter Attendance</strong>, find their entry in the Attendance list and use the pencil to change the class. Otherwise add them with the class they played (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>).</p>' +
                '<h3>Step 4: Set Them Up for Next Time</h3>' +
                '<ul>' +
                  '<li>Tell them their username and how to log in (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>).</li>' +
                  '<li>Next park day, they can scan a <strong>sign-in link</strong> QR code that you generate from the <strong>Sign-in Link</strong> tab and pick their own class.</li>' +
                  '<li>If you hold their waiver, mark them <strong>Waivered</strong> (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</li>' +
                '</ul>' +
                '<h3>If Something Goes Wrong</h3>' +
                '<ul>' +
                  '<li><strong>&ldquo;An account with this email already exists.&rdquo;</strong> The person (or someone using that email) already has a record. Search for them instead, or use a different email.</li>' +
                  '<li><strong>The scan says the link is invalid or expired.</strong> Self Registration codes last 15 minutes and work once. Close the window and click <strong>Self Registration</strong> again for a fresh code.</li>' +
                  '<li><strong>The scan says they are already registered.</strong> They are logged in to an ORK account on that phone. They only need to log in and use a sign-in link, not register again.</li>' +
                  '<li><strong>They do not show on the Players tab.</strong> That list refreshes every few minutes.</li>' +
                '</ul>'
            }
          ]
        },
        {
          id: 'kingdoms',
          title: 'Kingdoms',
          icon: 'fas fa-crown',
          articles: [
            {
              id: 'kingdom-overview',
              audience: 'player',
              related: ['kingdom-parks-map', 'kingdom-events', 'principalities', 'kingdom-admin'],
              title: 'Kingdom Profile Overview',
              body: '<h2>Kingdom Profile Overview</h2>' +
                '<p>A <strong>kingdom</strong> is a collection of parks organized under a single regional banner. Kingdoms typically cover a geographic area (like a state, group of states, or country) and oversee the parks within their borders.</p>' +
                '<h3>What You See on a Kingdom Profile</h3>' +
                '<p>The top of the kingdom profile shows a <strong>hero header</strong> with:</p>' +
                '<ul>' +
                  '<li><strong>Kingdom name</strong> and heraldry (coat of arms)</li>' +
                  '<li><strong>Entity type badge</strong> — indicates whether this is a <strong>Kingdom</strong> or a <strong>Principality</strong> (a sub-kingdom)</li>' +
                  '<li><strong>Monarch</strong> — the kingdom\'s current elected leader</li>' +
                '</ul>' +
                '<h3>Stats Cards</h3>' +
                '<p>Below the hero, four stats cards summarize the kingdom at a glance:</p>' +
                '<ul>' +
                  '<li><strong>Parks</strong> — the total number of active parks in the kingdom. Click to jump to the Parks tab.</li>' +
                  '<li><strong>Events</strong> — the number of upcoming events. Click to jump to the Events tab.</li>' +
                  '<li><strong>Avg / Week</strong> — the average number of unique player sign-ins per week across the kingdom (measured over 26 weeks)</li>' +
                  '<li><strong>Avg / Month</strong> — the average monthly player count across all parks</li>' +
                '</ul>' +
                '<h3>Sidebar</h3>' +
                '<p>The sidebar on the left contains:</p>' +
                '<ul>' +
                  '<li><strong>Officers</strong> — the kingdom\'s current officers (Monarch, Regent, Prime Minister, etc.). Kingdom admins can click the pencil icon to manage officer assignments.</li>' +
                  '<li><strong>About</strong> — the kingdom\'s description text, if one has been entered, along with a link to the kingdom website</li>' +
                  '<li><strong>Quick Links</strong> — shortcuts to search players, enter awards, view the kingdom map, browse companies and households, and find events</li>' +
                '</ul>'
            },
            {
              id: 'kingdom-parks-map',
              audience: 'player',
              related: ['kingdom-overview', 'park-overview', 'principalities'],
              title: 'Kingdom Parks & Map',
              body: '<h2>Kingdom Parks &amp; Map</h2>' +
                '<h3>Parks Tab</h3>' +
                '<p>The <strong>Parks</strong> tab is the default view on a kingdom profile and shows all active parks in the kingdom. You can view parks in three formats:</p>' +
                '<ul>' +
                  '<li><strong>Tile view</strong> (default) — visual cards showing each park\'s heraldry, name, title (Shire, Barony, etc.), and attendance statistics (average per week and per month)</li>' +
                  '<li><strong>List view</strong> — a detailed sortable table with columns for park name, type, average weekly attendance, average monthly attendance, total players (12 months), and total members</li>' +
                  '<li><strong>Map view</strong> — switches to the Map tab for a geographic view</li>' +
                '</ul>' +
                '<p>Click on any park tile or row to navigate to that park\'s profile page.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you are logged in and have a home park, it will be pinned to the first position and highlighted with a "Your Park" badge.</blockquote>' +
                '<h3>Understanding the Stats</h3>' +
                '<p>The park stats in the list view show:</p>' +
                '<ul>' +
                  '<li><strong>Avg/Wk</strong> — average unique sign-ins per week over the past 26 weeks</li>' +
                  '<li><strong>Avg/Mo</strong> — average unique sign-ins per month over the past 12 months</li>' +
                  '<li><strong>Total Players</strong> — distinct players who signed in at this park in the past 12 months (players may be counted at multiple parks)</li>' +
                  '<li><strong>Total Members</strong> — of those players, how many have this park set as their home park</li>' +
                '</ul>' +
                '<p>The list footer shows kingdom-wide totals for all columns.</p>' +
                '<h3>Map Tab</h3>' +
                '<p>The <strong>Map</strong> tab shows an interactive Google Map with pins for every park that has location data on file. You can:</p>' +
                '<ul>' +
                  '<li><strong>Click a pin</strong> to see the park\'s details in the sidebar panel (name, city, heraldry, description, and directions)</li>' +
                  '<li><strong>Navigate to the park</strong> by clicking the park name in the sidebar to visit its profile</li>' +
                  '<li><strong>Zoom and pan</strong> the map to explore the kingdom\'s geographic footprint</li>' +
                '</ul>' +
                '<p>If no parks have location data, the map will show a message indicating no location data is available.</p>'
            },
            {
              id: 'kingdom-events',
              audience: 'player',
              related: ['events-overview', 'creating-events', 'rsvp-attendance', 'park-schedule'],
              title: 'Kingdom Events & Calendar',
              body: '<h2>Kingdom Events &amp; Calendar</h2>' +
                '<p>The <strong>Events</strong> tab shows all upcoming events across the kingdom, including both kingdom-level events and park-level events, plus events other kingdoms host that your officers have chosen to share.</p>' +
                '<h3>Views</h3>' +
                '<p>You can switch between three views using the toolbar buttons:</p>' +
                '<ul>' +
                  '<li><strong>List view</strong> (default) — a sortable table showing the next date, event name, host park, and RSVP counts (Going and Interested). You can RSVP right from the list. Click any row to visit the event detail page.</li>' +
                  '<li><strong>Calendar view</strong> — a monthly calendar with color-coded entries. Blue entries are regular events; green entries are park days; <strong>Calendar Items</strong> (small entries such as reminders or officer meetings, explained <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">in the Glossary</a> and further down) use the color chosen for them.</li>' +
                  '<li><strong>Map view</strong> — a map with a pin for each upcoming event that has a location. Calendar Items and park days are not mapped, and a note under the map says how many events have no location.</li>' +
                '</ul>' +
                '<h3>Quick-Look Popup</h3>' +
                '<p>Click an event on the calendar to open a quick-look popup without leaving the page. It shows the event\'s heraldry, dates, time, host park, and description, with RSVP buttons. Click <strong>See Full Details</strong> to open the event page, or <strong>Close</strong> to keep browsing.</p>' +
                '<h3>Cancelled and Postponed Events</h3>' +
                '<p>These stay in the list and on the calendar, labelled <strong>Cancelled</strong> or <strong>Postponed</strong>, so that nobody turns up by mistake. Calendar apps subscribed to the kingdom calendar show the label too, the next time they refresh.</p>' +
                '<h3>Royal Attendance</h3>' +
                '<p>A crown icon next to an event means the Kingdom Monarch or Regent has RSVP\'d &mdash; hover it to see <strong>Kingdom Monarch in Attendance</strong> or <strong>Kingdom Regent in Attendance</strong>.</p>' +
                '<h3>Events Shared From Other Kingdoms</h3>' +
                '<p>When several kingdoms take part in an event, it still belongs to one of them. Officers of the other kingdoms can show it on their own Events tab. In the list it carries a <strong>Shared</strong> pill with the name of the kingdom hosting it, and clicking it opens the host&rsquo;s event page as usual. Shared events appear in the list view only, not in the calendar view, the map, or the calendar subscription.</p>' +
                '<p>To share an event with your kingdom, you need edit access to your kingdom; park officers cannot do it. The event must be published.</p>' +
                '<ol>' +
                '<li>Open the event&rsquo;s page and click <strong>Share with My Kingdom</strong> at the top. If you have access to more than one kingdom, the button reads <strong>Share with my kingdom(s)</strong> and opens a list to tick.</li>' +
                '<li>The button turns green and reads <strong>Shared with</strong> your kingdom.</li>' +
                '<li>To stop, click it again. It reads <strong>Stop Sharing?</strong> when you point at it.</li>' +
                '</ol>' +
                '<p>Sharing only changes where the event is listed. The host kingdom still owns the event, and RSVPs, sign-ins, credits and reports work exactly as before. People who can manage the event see a <strong>Shared with:</strong> list on its page. Officers of the host kingdom can click the &times; beside any kingdom there to remove it.</p>' +
                '<h3>Filters</h3>' +
                '<p>Use the <strong>Show</strong> filter buttons to control which events appear:</p>' +
                '<ul>' +
                  '<li><strong>Kingdom Events</strong> — events hosted by the kingdom itself (enabled by default)</li>' +
                  '<li><strong>Park Events</strong> — events hosted by individual parks (enabled by default)</li>' +
                  '<li><strong>Calendar Items</strong> — lightweight calendar entries (enabled by default)</li>' +
                  '<li><strong>Park Days</strong> — recurring park meetings (hidden by default; click to show)</li>' +
                '</ul>' +
                '<p>Multiple filters can be active at the same time. Toggle each one on or off independently.</p>' +
                '<h3>Calendar Subscription</h3>' +
                '<p>Click the <strong>RSS icon</strong> button in the toolbar to subscribe to the kingdom\'s event calendar. A popup appears with three options:</p>' +
                '<ul>' +
                  '<li><strong>Copy the URL</strong> — copies the ICS calendar feed URL to your clipboard for use in any calendar app</li>' +
                  '<li><strong>Add to Google Calendar</strong> — opens Google Calendar\'s subscription page with the URL pre-filled</li>' +
                  '<li><strong>webcal:// link</strong> — for apps that support the webcal protocol (such as Apple Calendar), click to add the feed directly</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> When you subscribe to the calendar feed, new events will automatically appear in your personal calendar app as they are added to the ORK.</blockquote>' +
                '<h3>Calendar Items</h3>' +
                '<p>Not everything on the calendar needs a full event page. A <strong>Calendar Item</strong> is a lightweight entry &mdash; a reminder, a deadline, an officer meeting, or a date to save. Items show a <strong>Calendar Item</strong> pill in the list, and clicking one opens its details. Calendar Items do <strong>not</strong> support RSVPs, sign-ins, schedules, attendance, heraldry, pricing, or event authorization lists; use an Amtgard Event for those.</p>' +
                '<p>To add one:</p>' +
                '<ol>' +
                  '<li><strong>Add Event</strong> &mdash; click it in the toolbar and choose <strong>Calendar Item</strong>.</li>' +
                  '<li><strong>Name</strong>, <strong>Start</strong> and <strong>End</strong> &mdash; fill them in, or tick <strong>All day</strong>. Add an optional <strong>Description</strong> and pick a <strong>Color</strong>.</li>' +
                  '<li><strong>Host Park</strong> &mdash; from a kingdom, leave it blank to make a kingdom-wide item.</li>' +
                  '<li><strong>Visibility</strong> &mdash; optionally limit who sees the item with one of the two options below, then save.</li>' +
                '</ol>' +
                '<p>Two options limit who sees a Calendar Item:</p>' +
                '<ul>' +
                  '<li><strong>Only Display to Officers</strong> &mdash; visible only to ORK admins and people serving as Monarch, Regent, Prime Minister, or Champion of this kingdom or park. Marked with a shield icon.</li>' +
                  '<li><strong>Only Display to Local Park/Kingdom Players</strong> &mdash; visible only to ORK admins and logged-in players whose home park (or kingdom, for kingdom-level items) matches. Marked with a map-pin icon.</li>' +
                '</ul>' +
                '<p>When you change a Calendar Item\'s start date, its end date moves by the same amount, so the item keeps its length.</p>' +
                '<h3>Creating Events</h3>' +
                '<p>Kingdom admins will see an <strong>Add Event</strong> button in the toolbar to create new kingdom-level events, park events (by choosing a Host Park), or Calendar Items. See <a href="#help/creating-events" class="orkdoc-xref" data-doc="creating-events">Creating Events</a> for the details.</p>'
            },
            {
              id: 'kingdom-admin',
              officer: true,
              audience: 'officer',
              related: ['permissions', 'court-planner', 'reports-overview', 'principalities'],
              title: 'Kingdom Administration',
              body: '<h2>Kingdom Administration</h2>' +
                '<p>Kingdom officers with admin permissions have access to additional management features. These are only visible to authorized users.</p>' +
                '<h3>Admin Buttons</h3>' +
                '<p>Kingdom admins will see these buttons in the hero header:</p>' +
                '<ul>' +
                  '<li><strong>Enter Awards</strong> — opens a modal to grant awards or officer titles to players in the kingdom</li>' +
                  '<li><strong>Bonus Credits</strong> — shown to officers who may grant bonus credits</li>' +
                  '<li><strong>Admin</strong> — opens the <strong>Kingdom Administration</strong> modal</li>' +
                '</ul>' +
                '<h3>The Kingdom Administration Modal</h3>' +
                '<p>The modal is divided into panels you expand one at a time:</p>' +
                '<ul>' +
                  '<li><strong>Kingdom Details</strong> — the kingdom\'s name, abbreviation, description, and website URL</li>' +
                  '<li><strong>Configuration</strong> — kingdom settings such as attendance minimums, <strong>Award Recommendations Visibility</strong>, and (for kingdoms with principalities) <strong>Include Principality in Statistics</strong>; press <strong>Save Configuration</strong> when done</li>' +
                  '<li><strong>Park Titles</strong> — the park titles your kingdom uses and the minimum attendance for each</li>' +
                  '<li><strong>Awards</strong> — your kingdom\'s award list</li>' +
                  '<li><strong>Edit Parks</strong> — each park\'s name, title, abbreviation and Active setting; press <strong>Save Parks</strong> when done</li>' +
                  '<li><strong>Operations</strong> — <strong>Reset Waivers</strong> (anyone with Edit access or higher at the kingdom, or an ORK administrator) and the kingdom\'s <strong>Active Status</strong> (ORK administrators only)</li>' +
                '</ul>' +
                '<h3>What Each Panel Changes</h3>' +
                '<p>Opening a panel changes nothing. Only the Save or action buttons do. This is what each one touches and whether you can take it back:</p>' +
                '<table>' +
                '<thead><tr><th>Panel</th><th>What it changes</th><th>Can you undo it?</th><th>Leave alone?</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>Kingdom Details</td><td>The name, abbreviation, description and website shown on your kingdom page</td><td>Yes &mdash; edit it back</td><td>Rarely changed</td></tr>' +
                '<tr><td>Configuration</td><td>Kingdom-wide settings (see below) that change what reports show</td><td>Yes &mdash; change the value back and save</td><td>Usually, unless the Monarch has agreed</td></tr>' +
                '<tr><td>Park Titles</td><td>The park types your kingdom uses and the minimum attendance for each</td><td>Yes</td><td>Usually</td></tr>' +
                '<tr><td>Awards</td><td>Your kingdom&rsquo;s award list: aliases and kingdom-specific awards</td><td>Edits yes. Deleting an entry is a different matter: check with your Monarch first</td><td>Change only between courts</td></tr>' +
                '<tr><td>Edit Parks</td><td>One park&rsquo;s name, type, abbreviation and Active/Retired setting</td><td>Yes</td><td>Rarely changed</td></tr>' +
                '<tr><td>Operations &mdash; Reset Waivers</td><td>Marks every player in the kingdom as having no waiver on file</td><td><strong>No</strong> &mdash; there is no undo button</td><td><strong>Yes. Leave alone.</strong></td></tr>' +
                '<tr><td>Operations &mdash; Active Status</td><td>Marks the whole kingdom Retired, or back to Active</td><td>Yes (Restore to Active), but only an ORK administrator can do it</td><td><strong>Yes. Leave alone.</strong></td></tr>' +
                '</tbody></table>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> <strong>Reset Waivers</strong> is a bulk action. It sets every player whose home is in this kingdom (not In Memoriam players) to <em>no waiver on file</em>, and it cannot be undone. It does not touch dues or attendance, and it does not reach players whose home is in a principality. The ORK asks you to confirm and writes the action, with the list of players it cleared, to the Audit Log, but nothing restores the waivers for you. Players then have to be re-waivered one by one. Do not press it mid-reign unless your kingdom has agreed to it.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Keeping control of it:</strong> the ORK has no setting to restrict Reset Waivers to one person; anyone with Edit access or higher at the kingdom sees it. A Monarch should therefore name, in the officer handoff, who may open Operations, and give kingdom access only to people who need it. After the fact, the action is written to the Audit Log (the entry names the person who pressed it and lists the players it cleared). The Audit Log can be opened only by ORK administrators (see <a href="#help/audit-log" class="orkdoc-xref" data-doc="audit-log">Audit Log</a>), so ask one to look up who pressed it: set <strong>Affected Record</strong> to the kingdom and widen the date range.</blockquote>' +
                '<h3>Operations: Reset Waivers and Active Status</h3>' +
                '<ul>' +
                  '<li><strong>Reset Waivers</strong> &mdash; the red button in the Operations panel. It is not on the Admin Tasks tab and cannot be triggered by accident: it opens a confirmation (&ldquo;This will reset all waivers for this kingdom. This action cannot be undone.&rdquo;) and does nothing until you confirm. It is for a kingdom that re-collects waivers on a schedule, such as a new waiver form. Anyone with Edit-level access or higher to the kingdom (which includes the seated Monarch, Regent and Prime Minister), or an ORK administrator, can use it; see Who Can Press Reset Waivers above for park officers.</li>' +
                  '<li><strong>Active Status</strong> &mdash; shown only to ORK administrators. <strong>Mark Inactive</strong> sets the kingdom to <strong>Retired</strong> (the panel says &ldquo;Inactive&rdquo;; it is the same status) and <strong>Restore to Active</strong> reverses it. Retired kingdoms are listed on the administrators&rsquo; Inactive Parks &amp; Kingdoms report (see <a href="#help/inactivity-reports" class="orkdoc-xref" data-doc="inactivity-reports">Inactive Parks &amp; Kingdoms</a>). Do not ask for it except on an official decision of the kingdom.</li>' +
                '</ul>' +
                '<h3>Retired Versus Inactive</h3>' +
                '<p>The words are used for three different things. If the Operations panel is what brought you here: <strong>Active Status</strong> there is the <em>kingdom&rsquo;s own</em> status, and has nothing to do with whether any player is inactive.</p>' +
                '<ul>' +
                  '<li><strong>Retired</strong> (for a park or kingdom) &mdash; a status someone sets on the park or kingdom itself: <strong>Active (uncheck to mark Retired)</strong> in <strong>Edit Parks</strong>, or <strong>Active Status</strong> in Operations. Use it for a chapter that has closed. It is a deliberate choice and is the same as &ldquo;Inactive&rdquo; on the Operations button.</li>' +
                  '<li><strong>Inactive</strong> (for a player) &mdash; a player flagged inactive on their record. Players like this are listed last, with an inactive tag, and adding attendance for them reactivates them. The player search in the Enter Awards window marks them <em>(Inactive)</em> but still lets you pick them. Separately, the <strong>Active Players</strong> report counts only players who meet the attendance minimums in your Configuration panel (see below), so a player can be missing from that report without being flagged inactive.</li>' +
                  '<li><strong>Retired</strong> (for a player) &mdash; a status on a player&rsquo;s own record (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>). It is separate from both of the above.</li>' +
                '</ul>' +
                '<p>Your kingdom\'s <strong>Awards</strong> panel is where you add an <strong>award alias</strong> (your kingdom\'s own name or variant for a standard award or title) or a <strong>kingdom-specific award</strong> that only your kingdom gives. Each can carry a Reign Limit, Month Limit, a Title? flag and a Title Class. Park officers can open this modal too. Reset Waivers there acts on the whole kingdom, so it works only for people with Edit access or higher at the kingdom itself (a park Prime Minister has that for the park, not the kingdom). Active Status is shown only to ORK administrators.</p>' +
                '<h3>Who Can Press Reset Waivers</h3>' +
                '<table><thead><tr><th>You are</th><th>Where you see it</th><th>What it clears</th></tr></thead><tbody>' +
                '<tr><td>Kingdom Monarch, Regent or Prime Minister, or anyone with kingdom Edit or Create access</td><td>Operations panel of the kingdom Admin modal</td><td>Every player whose home is in the kingdom</td></tr>' +
                '<tr><td>Park Monarch, Regent or Prime Minister, or anyone with park Edit or Create access</td><td>Operations panel of your own park\'s Admin modal (see <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>). Not in the kingdom modal.</td><td>Only players whose home is that park</td></tr>' +
                '<tr><td>ORK administrator</td><td>Either place</td><td>Whichever you open</td></tr>' +
                '<tr><td>Anyone else, including a Champion, GMR or a player with no authority</td><td>Not offered, and the server refuses it</td><td>Nothing</td></tr>' +
                '</tbody></table>' +
                '<p>So a park Prime Minister can reach Reset Waivers for their own park only, behind a confirmation, and cannot touch another park or the kingdom. Create access includes Edit, so seated Monarchs, Regents and Prime Ministers all qualify at their own level.</p>' +
                '<h3>Officer Handoff at Reign Change</h3>' +
                '<p>Officers are changed with the pencil icon next to <strong>Officers</strong> in the sidebar (see Managing Officers below). A good handoff checklist: seat the new officers, then check that the new Monarch, Regent and Prime Minister can see the <strong>Enter Awards</strong> button and the Court Planner; reconcile any open courts and pending recommendations; and ask outgoing officers to finish recording courts before they leave, since the recorder is the Prime Minister unless another person was chosen.</p>' +
                '<h3>Handing Over Officer Access</h3>' +
                '<p>Seating an officer and granting access are two screens, but for the three main seats the first does the second for you.</p>' +
                '<table>' +
                '<thead><tr><th>Office</th><th>Access that comes with the seat</th><th>What that means for court</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>Monarch</td><td>Create at the kingdom</td><td>Sees Enter Awards and the Court Planner; can plan, run and complete courts</td></tr>' +
                '<tr><td>Regent</td><td>Create at the kingdom</td><td>Same as the Monarch</td></tr>' +
                '<tr><td>Prime Minister</td><td>Create at the kingdom</td><td>Same as the Monarch; also the default court recorder</td></tr>' +
                '<tr><td>Champion, GMR</td><td>None &mdash; a title only</td><td>Nothing extra</td></tr>' +
                '</tbody></table>' +
                '<ol>' +
                  '<li>Click the <strong>pencil icon</strong> next to <strong>Officers</strong> in the sidebar and pick the new Monarch, Regent and Prime Minister. <strong>The pencil is shown only to people with Create access at the kingdom</strong> (a seated Monarch, Regent or Prime Minister, or an ORK administrator). The ORK would accept Edit access, but the page does not show the pencil to an Edit-only holder, so do not count on seeing it. If you cannot see the pencil, you cannot seat anyone from your own screen.</li>' +
                  '<li>The access tied to each seat moves from the old holder to the new one in the same step. You do not add it under <strong>Roles &amp; Permissions</strong>, and the outgoing officer loses it.</li>' +
                  '<li>Check it worked: the new officer should see <strong>Roles &amp; Permissions</strong> in the admin menu and be listed there marked &ldquo;via officer&rdquo;. If the menu is missing, ask them to sign out and back in.</li>' +
                  '<li>Use <strong>Roles &amp; Permissions</strong> only for people who need access <em>without</em> a seat, such as a deputy who plans courts. Edit access is enough to plan courts.</li>' +
                '</ol>' +
                '<p>The ORK does not give the Monarch, Regent and Prime Minister different rights; any split of duties is your kingdom&rsquo;s own custom. For the full model see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>. Whether a particular button (recommendations, scroll printing) appears is covered in <a href="#help/recommendations-manager" class="orkdoc-xref" data-doc="recommendations-manager">Recommendations Manager</a> and <a href="#help/officer-scroll-printing" class="orkdoc-xref" data-doc="officer-scroll-printing">Printing Scrolls as an Officer</a>.</p>' +
                '<h3>Configuration Settings</h3>' +
                '<p>These are the settings in the <strong>Configuration</strong> panel. Which rows you see depends on your kingdom. Changing one rewrites what reports show from the next time they are opened, but it does not change any player&rsquo;s record, so it can be set back. Change them only with your Monarch&rsquo;s agreement.</p>' +
                '<ul>' +
                  '<li><strong>Recommendation Visibility</strong> &mdash; <em>Public</em> means any logged-in player can see recommendations (never visitors who are not logged in); <em>Private</em> means only the monarchy and the person who submitted a recommendation can see it. See <a href="#help/award-recommendations" class="orkdoc-xref" data-doc="award-recommendations">Award Recommendations</a>.</li>' +
                  '<li><strong>Attendance minimums</strong> &mdash; the weekly, daily and credit minimums (each counted over the last 6 months, blank means not required) and the monthly credit cap (extra credits in a month are not counted). They decide who appears on the <strong>Active Players</strong> report for your kingdom and parks. Change them mid-year and that report changes the next time it is opened; nobody&rsquo;s attendance is altered. Voting eligibility is worked out separately, from the voting rules printed at the top of the Voting Eligible report (see <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a>).</li>' +
                  '<li><strong>Count Online Attendance</strong> &mdash; shown only to kingdoms with voting rules. When off, sign-ins marked Online do not count toward voting eligibility. Nothing else is affected.</li>' +
                  '<li><strong>Include Principality in Statistics</strong> &mdash; shown only to kingdoms with principalities (next section).</li>' +
                  '<li><strong>Reeve&rsquo;s Test</strong> and <strong>Corpora Test</strong> &mdash; switch the qualification test on or off for your kingdom (see <a href="#help/qualtests-setup" class="orkdoc-xref" data-doc="qualtests-setup">Setting Up Qualification Tests</a>).</li>' +
                '</ul>' +
                '<h3>Include Principality in Statistics</h3>' +
                '<p>This setting appears only for kingdoms that have principalities. When it is on, the kingdom\'s statistics, graphs, and reports include the relevant figures from its principalities, such as attendance and player counts. Each principality\'s parks are still listed in their own sections, so nothing is counted twice. It is off by default for a new kingdom. <a href="#help/principalities" class="orkdoc-xref" data-doc="principalities">Principalities</a> lists the reports it changes and the ones it does not, and who should agree before you flip it.</p>' +
                '<h3>Admin Tasks Tab</h3>' +
                '<p>The <strong>Admin Tasks</strong> tab provides quick access to common administrative actions, organized into groups:</p>' +
                '<ul>' +
                  '<li><strong>Players</strong>' +
                    '<ul>' +
                      '<li><strong>Create Player</strong> — add a new player record to a park in the kingdom</li>' +
                      '<li><strong>Move Player</strong> — transfer a player from one park to another</li>' +
                      '<li><strong>Merge Players</strong> — combine duplicate player records</li>' +
                      '<li><strong>Suspensions</strong> — view suspended players</li>' +
                    '</ul>' +
                  '</li>' +
                  '<li><strong>Kingdom</strong>' +
                    '<ul>' +
                      '<li><strong>Roles &amp; Permissions</strong> — manage who has admin access to the kingdom</li>' +
                      '<li><strong>Claim Park</strong> — adopt an unaffiliated park into the kingdom</li>' +
                    '</ul>' +
                  '</li>' +
                '</ul>' +
                '<p>Depending on your permissions, the tab can also include <strong>Surveys</strong>, <strong>Scrolls</strong>, and <strong>Tests</strong> groups and a collapsible <strong>Court Planner</strong> section. Kingdom details, configuration, awards, and park titles are edited from the <strong>Admin</strong> button&rsquo;s Kingdom Administration modal.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Reset Waivers is not on this tab.</strong> It lives only in the <strong>Operations</strong> panel of the Admin modal, behind a confirmation. The controls here that change many records are <strong>Merge Players</strong> (combines two player records, see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>) and <strong>Move Player</strong> (changes a player&rsquo;s home park; it is recorded in the Audit Log). Nothing on this tab marks a whole kingdom or park Retired.</blockquote>' +
                '<h3>Who Can Move Players</h3>' +
                '<p>Moving a player is a <strong>Create</strong>-level power. You can move a player if you hold Create authority over either the park they are leaving or the park they are joining &mdash; directly, or through Create authority over that park\'s kingdom. The move carries the player\'s kingdom with it, so a receiving park\'s Prime Minister can transfer in a player from another kingdom. Edit-level authority is not enough, and the <strong>Move Player</strong> button on a player\'s profile only appears for officers who can actually make the move. Every move is recorded in the <a href="#help/audit-log" class="orkdoc-xref" data-doc="audit-log">Audit Log</a>.</p>' +
                '<h3>Managing Parks</h3>' +
                '<p>On the <strong>Parks</strong> tab, kingdom admins will see:</p>' +
                '<ul>' +
                  '<li>An <strong>Add Park</strong> button to create a new park under the kingdom</li>' +
                  '<li>A <strong>pencil icon</strong> on each park row (in list view) to edit that park\'s details</li>' +
                '</ul>' +
                '<h3>Managing Officers</h3>' +
                '<p>Click the <strong>pencil icon</strong> next to Officers in the sidebar to assign or vacate kingdom officer positions. A kingdom\'s officer must be a member of the kingdom <em>or one of its principalities</em> &mdash; the player search in this dialog covers both, and shows each player\'s kingdom and park abbreviations. Members of the parent kingdom cannot be seated in a principality\'s offices, and players from unrelated kingdoms are refused.</p>' +
                '<h3>Reports Tab</h3>' +
                '<p>The <strong>Reports</strong> tab offers an extensive library of kingdom-wide reports in five groups &mdash; <strong>Players</strong>, <strong>Awards</strong>, <strong>Attendance</strong>, <strong>Other</strong>, and <strong>Find</strong>. See <a href="#help/reports-overview" class="orkdoc-xref" data-doc="reports-overview">Reports Overview</a> for the full list. Kingdom officers also see <a href="#help/player-recruitment" class="orkdoc-xref" data-doc="player-recruitment">Player Recruitment</a> in the Players group, which shows how new players found Amtgard and how many stayed. The <strong>All Time</strong> attendance report asks you to confirm before it starts, because it can take up to a minute to build.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Some reports are only available to logged-in users. If you see a message about logging in, sign in to your ORK account to access the full report library.</blockquote>'
            },
            {
              id: 'new-monarch-start-here',
              officer: true,
              audience: 'officer',
              related: ['kingdom-admin', 'permissions', 'court-planner', 'giving-awards', 'smart-court', 'recommendations-manager'],
              title: 'Start Here: New Monarch',
              body: '<h2>Start Here: New Monarch</h2>' +
                '<p>You have just been seated as a kingdom Monarch (or a park Monarch with a smaller version of the same to-do list). This page puts the right articles in order. Nothing here is new information; it is the path through it.</p>' +
                '<h3>Day One: Make Sure the Seats Are Right</h3>' +
                '<ol>' +
                '<li>Ask the outgoing Monarch, Regent or Prime Minister to seat you and your officers with the <strong>pencil icon</strong> next to <strong>Officers</strong> on the kingdom page. Only people with Create access see that pencil, which in practice means a seated Monarch, Regent or Prime Minister, or an ORK administrator. If the outgoing officers are gone or cannot be reached, ask an ORK administrator to seat you.</li>' +
                '<li>Seating a Monarch, Regent or Prime Minister also gives them Create access to the kingdom. You do not add them again in Roles &amp; Permissions. Champion and GMR carry no access. See <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a>.</li>' +
                '<li>Check it worked: open the kingdom page and look for <strong>Enter Awards</strong> and the <strong>Admin</strong> button. Ask your Regent and Prime Minister to check theirs, and to look for <strong>Roles &amp; Permissions</strong> in the admin menu.</li>' +
                '<li>Add anyone who needs access <em>without</em> a seat, such as a deputy who plans courts, under <strong>Roles &amp; Permissions</strong> (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>).</li>' +
                '</ol>' +
                '<h3>First Week</h3>' +
                '<ul>' +
                '<li><strong>Read your kingdom&rsquo;s award list</strong> &mdash; the Awards panel in the Admin modal, or the Award dropdown in <strong>Enter Awards</strong> (see <a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>).</li>' +
                '<li><strong>Look at what is waiting for you</strong> &mdash; open the Recommendations Manager for open recommendations (see <a href="#help/recommendations-manager" class="orkdoc-xref" data-doc="recommendations-manager">Recommendations Manager</a>).</li>' +
                '<li><strong>Leave the Operations panel alone</strong> &mdash; Reset Waivers cannot be undone. Change Configuration settings only after talking to your officers.</li>' +
                '<li><strong>Check who has been recording</strong> &mdash; open <strong>Reports</strong> and look at the Active Players and Voting Eligible reports, so you know what the numbers mean before someone asks (see <a href="#help/reports-overview" class="orkdoc-xref" data-doc="reports-overview">Reports Overview</a>).</li>' +
                '</ul>' +
                '<h3>Three Weeks Before Your First Court</h3>' +
                '<table>' +
                '<thead><tr><th>When</th><th>Do this</th><th>Read</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>3 weeks out</td><td>Fix the date and event. Decide who your herald and <strong>recorder</strong> are (the Prime Minister by default). Skim open recommendations. Ask your Prime Minister which awards the kingdom reserves for kingdom court.</td><td><a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a></td></tr>' +
                '<tr><td>2 weeks out</td><td>Open the <strong>Ladder Award Grid</strong> and look for players who are overdue. In the Court Planner, plan the court, use <strong>Add from Recs</strong>, and write a Public Comment for each line. Assign scroll and regalia makers on the Resource Planning tab.</td><td><a href="#help/smart-court" class="orkdoc-xref" data-doc="smart-court">Smart Court</a></td></tr>' +
                '<tr><td>1 week out</td><td>Check the list for duplicates and wrong ranks. Print the court packet and any scrolls. Publish the court and choose Run at Court or Lock as Plan. Publish only when the order is final: reordering is off once published, and Return to Planning reopens it.</td><td><a href="#help/officer-scroll-printing" class="orkdoc-xref" data-doc="officer-scroll-printing">Printing Scrolls as an Officer</a></td></tr>' +
                '<tr><td>Court day</td><td>Grant or Skip each line as the herald calls it (or record afterwards from the printed Court Record).</td><td><a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a></td></tr>' +
                '<tr><td>After court</td><td>Run the checklist, press <strong>Complete Court</strong>, then open two or three recipients&rsquo; profiles to confirm. Fix mistakes with <strong>Edit award</strong> or revoke.</td><td><a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a></td></tr>' +
                '</tbody></table>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Two things cannot be undone: <strong>Complete Court</strong> (corrections are made on each player&rsquo;s record afterwards) and <strong>Reset Waivers</strong> in the Admin modal.</blockquote>' +
                '<h3>Handing the Reign On</h3>' +
                '<p>At the next Coronation the Monarch, Regent and Prime Minister are re-seated the same way, and the access moves with the seat. Before you leave office: finish recording and complete any open courts (the court recorder is the Prime Minister unless another person was chosen), clear or hand over open recommendations, and check the incoming officers can see the Court Planner.</p>' +
                '<h3>Words You Will Hear</h3>' +
                '<p>See the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a> for Amtgard and ORK terms. In this section: a <em>ladder</em> award has numbered ranks, and a <em>recorder</em> is the officer who records a court&rsquo;s grants.</p>'
            },
            {
              id: 'principalities',
              audience: 'player',
              related: ['kingdom-overview', 'kingdom-parks-map', 'kingdom-admin'],
              title: 'Principalities',
              body: '<h2>Principalities</h2>' +
                '<p>A <strong>principality</strong> is a sub-kingdom that exists within a larger kingdom. Principalities are an intermediate level of organization between individual parks and the full kingdom.</p>' +
                '<h3>What Is a Principality?</h3>' +
                '<p>In Amtgard\'s organizational structure, some kingdoms contain principalities — groups of parks that are organized together within the kingdom\'s borders. A principality:</p>' +
                '<ul>' +
                  '<li>Belongs to a parent kingdom</li>' +
                  '<li>Has its own set of officers (Monarch, Regent, etc.)</li>' +
                  '<li>Can manage its own awards</li>' +
                  '<li>Contains one or more parks</li>' +
                  '<li>Operates semi-independently while remaining part of the parent kingdom</li>' +
                '</ul>' +
                '<h3>Identifying Principalities</h3>' +
                '<p>On a kingdom or principality profile page, you can tell whether you\'re looking at a kingdom or principality by the <strong>entity type badge</strong> in the hero header. It will read either "Kingdom" or "Principality."</p>' +
                '<h3>Principalities on the Parks Tab</h3>' +
                '<p>Principalities no longer have a tab of their own. If a kingdom contains principalities, they appear on the kingdom\'s <strong>Parks</strong> tab, below the kingdom\'s own parks. Each principality is shown with its heraldry and name (click it to visit the principality\'s profile), followed by its parks &mdash; as tiles in tile view, or as a separate table with its own totals in list view.</p>' +
                '<p>On the kingdom <strong>Map</strong>, principality parks use a different pin color from the kingdom\'s own parks, with a legend telling them apart, and the map sidebar shows which principality a park belongs to.</p>' +
                '<p>A principality\'s profile page looks and works the same as a kingdom profile — with parks, events, a map, players, and reports — but scoped to the parks within that principality. A link to its parent kingdom appears above the principality\'s name in the hero header.</p>' +
                '<h3>Principality Members and Kingdom Offices</h3>' +
                '<p>Because a principality is part of its kingdom, its members may hold the parent kingdom\'s officer seats. When a kingdom officer assigns an office, the player search includes members of the kingdom\'s principalities. This does not work the other way: a member of the parent kingdom cannot be seated in one of its principality\'s offices.</p>' +
                '<h3>Principalities in Kingdom Statistics</h3>' +
                '<p>A kingdom with principalities can choose whether its statistics include them. When the kingdom\'s <strong>Include Principality in Statistics</strong> setting is on, kingdom-level statistics, graphs, and reports fold in the principalities\' figures, such as attendance and player counts. When it is off, the kingdom\'s figures cover only its own parks.</p>' +
                '<h3>Which Reports the Setting Changes</h3>' +
                '<p>The setting folds principality players and parks into the kingdom view of these (the reports below):</p>' +
                '<ul>' +
                  '<li><strong>Active Players</strong> and the player roster</li>' +
                  '<li>Attendance reports, attendance by date, park attendance, new-player attendance, Player Recruitment, and the monthly attendance charts and park averages</li>' +
                  '<li>Award reports such as player awards, custom awards and class masters; Reeve and Corpora qualified lists</li>' +
                  '<li><strong>Award Recommendations</strong> lists and their count badge (see <a href="#help/recommendations-manager" class="orkdoc-xref" data-doc="recommendations-manager">Recommendations Manager</a>)</li>' +
                  '<li>The kingdom page&rsquo;s statistics and events, the Population Explorer, Park Activity and Inactive Parks</li>' +
                '</ul>' +
                '<p>It does <strong>not</strong> change <strong>Dues Paid</strong> or <strong>Voting Eligible Players</strong>: those two do not read the setting, so a principality&rsquo;s members are not added to them by turning it on. Treat the list above as a guide for the reports named; a report not named here has not been checked. If a total matters for a vote or a bylaw, ask your Monarch whether the setting may be flipped for a quick comparison. It is safe and fully reversible: it changes only which players the reports count, not any record, and switching it back restores the old figures.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Who decides:</strong> the ORK does not require anyone&rsquo;s approval. Anyone with Edit-level access to the kingdom can change it in the Configuration panel of the Kingdom Administration modal (see <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a>). Because it changes the numbers every officer and Monarch quotes, agree it with the kingdom Monarch and the principality&rsquo;s Monarch first. Flipping it is harmless to records: switch it back and the old figures return.</blockquote>' +
                '<h3>How Principalities Are Created</h3>' +
                '<p>Principalities are set up by ORK administrators and cannot be created by kingdom or park officers directly. If your kingdom is forming a new principality, contact your kingdom\'s Monarch or the ORK administrators for assistance.</p>' +
                '<p>ORK administrators also see a <strong>Principality Status</strong> panel in a principality\'s Kingdom Administration modal, where they can <strong>Change Sponsor Kingdom</strong> or <strong>Convert to Kingdom</strong>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Principality sections only appear on the Parks tab of kingdoms that actually have principalities. If you don\'t see any, the kingdom has no principalities.</blockquote>'
            }
          ]
        },

        {
          id: 'awards',
          title: 'Awards & Honors',
          icon: 'fas fa-award',
          articles: [
            {
              id: 'understanding-awards',
              audience: 'player',
              related: ['viewing-awards', 'award-recommendations', 'custom-titles', 'amtgard-classes'],
              title: 'Understanding Awards',
              body: '<h2>Understanding Awards</h2>' +
                '<p>Awards are one of the core ways Amtgard recognizes achievement, service, and excellence. The ORK tracks every award given to every player, building a permanent record of accomplishments across the game.</p>' +
                '<h3>Ladder Awards</h3>' +
                '<p>Ladder awards are progression-based honors that advance through ranks, usually <strong>1 through 10</strong> (a few older or kingdom-specific ladders, such as the Order of the Zodiac, run longer). Each rank represents a deeper level of achievement in the award\'s area, and ranks are normally earned in order. &ldquo;Consecutively&rdquo; means one step at a time: Order of the Rose 2 comes after Order of the Rose 1, then 3, and so on, rather than jumping straight to a high rank. How long a rank takes, how many recognitions it needs and whether there is a minimum wait between ranks are decided by your kingdom (usually in its governing documents, called the Corpora; see the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>), not by the ORK. The ORK records the rank the officer enters and, when you recommend or give an award, shows the ranks a player already holds so you can pick the next one. When you recommend, you can suggest a rank above the next one if you believe they have earned it, but you cannot recommend a rank they already hold. The awards below are the standard ladders found in most kingdoms; each kingdom decides which orders it actually uses (see Kingdom &amp; Park Awards below):</p>' +
                '<ul>' +
                '<li><strong>Order of the Rose</strong> &mdash; service to the club not necessarily related to an elected office</li>' +
                '<li><strong>Order of the Smith</strong> &mdash; organizing and running battlegames, quests, workshops, and demonstrations</li>' +
                '<li><strong>Order of the Lion</strong> &mdash; going above and beyond the call of duty in office, or leadership outside of office</li>' +
                '<li><strong>Order of the Crown</strong> &mdash; serving with excellence in an elected office, from local to kingdom level</li>' +
                '<li><strong>Order of the Owl</strong> &mdash; construction sciences: weapon and armor construction, furniture, shoes, belts, and more</li>' +
                '<li><strong>Order of the Dragon</strong> &mdash; the arts: performance, painting, sculpting, photography, cooking, writing, acting, and role-playing</li>' +
                '<li><strong>Order of the Garber</strong> &mdash; creation of garb: tabards, pants, cloaks, gloves, sashes, pouches, and more</li>' +
                '<li><strong>Order of the Warrior</strong> &mdash; fighting prowess, following a regimented tournament-based progression</li>' +
                '<li><strong>Order of Battle</strong> &mdash; tactical skill and effectiveness in class battlegaming, from individual play to commanding teams</li>' +
                '</ul>' +
                '<h3>Masterhoods</h3>' +
                '<p>Earning your <strong>tenth rank</strong> in a ladder award makes you eligible for a <strong>Masterhood</strong> &mdash; a title recognizing deep expertise in that field. Having the tenth rank does not automatically grant masterhood; it must be bestowed by the monarchy when you have demonstrated obvious expertise. The masterhoods are:</p>' +
                '<ul>' +
                '<li><strong>Master Rose</strong>, <strong>Master Smith</strong>, <strong>Master Lion</strong>, <strong>Master Crown</strong>, <strong>Master Owl</strong>, <strong>Master Dragon</strong>, <strong>Master Garber</strong></li>' +
                '<li><strong>Warlord</strong> (Warrior masterhood) and <strong>Battlemaster</strong> (Battle masterhood)</li>' +
                '</ul>' +
                '<h3>Knighthood</h3>' +
                '<p>Achieving a Masterhood makes a player <strong>eligible</strong> for Knighthood in the corresponding order. Knighthood recognizes both skill and character. The five orders of Knighthood are:</p>' +
                '<ul>' +
                '<li><strong>Knight of the Flame</strong> &mdash; eligible after obtaining Master Rose, Master Smith, or Master Lion</li>' +
                '<li><strong>Knight of the Crown</strong> &mdash; eligible after obtaining Master Crown</li>' +
                '<li><strong>Knight of the Serpent</strong> &mdash; eligible after obtaining Master Owl, Master Dragon, or Master Garber</li>' +
                '<li><strong>Knight of the Sword</strong> &mdash; eligible after obtaining the title of Warlord</li>' +
                '<li><strong>Knight of Battle</strong> &mdash; eligible after obtaining the title of Battlemaster</li>' +
                '</ul>' +
                '<h3>Title Awards</h3>' +
                '<p>Titles reflect nobility and special status. They include ranks of the peerage such as Lord/Lady, Baron/Baroness, Duke/Duchess, and the Knighthoods above. Titles are displayed prominently on a player\'s profile.</p>' +
                '<p>Besides the standard titles, your kingdom can give <strong>Custom Titles</strong> for one-off recognition. To see how they look and how they are given, read <a href="#help/custom-titles" class="orkdoc-xref" data-doc="custom-titles">Custom Titles</a>. A <strong>Paragon</strong> (see the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>) is the award an officer grants to a player who is an excellent example of their class.</p>' +
                '<h3>Titles vs Orders: A Comparison</h3>' +
                '<p>An <strong>order</strong> (a ladder award such as the Order of the Rose) is a series of ranks recognising the same kind of contribution again and again. A <strong>title</strong> is a single status, such as Lord or Knight. The ORK records both but does not decide the criteria; those come from your kingdom\'s governing documents and the officers who give awards.</p>' +
                '<table><thead><tr><th>Kind</th><th>How you get it</th><th>Who gives it</th><th>Where it shows on a profile</th></tr></thead><tbody>' +
                '<tr><td>Ladder award (Order of the Rose, Smith, and so on), ranks 1&ndash;10</td><td>Recognised for service or skill, one rank at a time</td><td>Officers, usually at court; anyone can recommend</td><td><strong>Awards</strong> tab, with a ladder progress bar</td></tr>' +
                '<tr><td>Masterhood (Master Rose, Warlord, Battlemaster, and so on)</td><td>After rank 10 of the matching ladder, when the monarchy decides you have shown obvious expertise</td><td>The monarchy</td><td><strong>Titles</strong> tab</td></tr>' +
                '<tr><td>Knighthood</td><td>After the matching Masterhood; recognises skill and character</td><td>The monarchy</td><td><strong>Titles</strong> tab, plus a belt icon on the profile header</td></tr>' +
                '<tr><td>Peerage title (Lord/Lady, Baron/Baroness, Duke/Duchess)</td><td>Set by your kingdom\'s rules; the ORK only records that it was given</td><td>The monarchy or the officers your kingdom authorises</td><td><strong>Titles</strong> tab</td></tr>' +
                '<tr><td>Custom Award or Custom Title</td><td>A one-off recognition outside the standard list</td><td>Officers</td><td>Custom Award: Awards tab. Custom Title: Titles tab</td></tr>' +
                '<tr><td>Beltline title (Squire, Man-at-Arms, Page, Apprentice)</td><td>Another player takes you on: a Knight takes a Squire, a Paragon takes an Apprentice, and so on</td><td>The two players, who record it themselves with <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>, or an officer</td><td><strong>Titles</strong> tab, and the beltline cards on the About tab</td></tr>' +
                '<tr><td>Office (Monarch, Champion, Prime Minister, and so on)</td><td>Holding the office</td><td>Recorded when the officer is seated</td><td><strong>Titles</strong> tab, no rank</td></tr>' +
                '</tbody></table>' +
                '<p>Masterhoods and Knighthoods can be recommended in the ORK just like any other award: they have their own groups (<strong>Masterhoods</strong>, <strong>Knighthoods</strong>) in the recommendation form\'s Award dropdown. The monarchy still decides and grants them. You and your friends do not have to do anything else; a recommendation, and seconds from others who agree, simply tell the monarchy that people want it considered. See <a href="#help/award-recommendations" class="orkdoc-xref" data-doc="award-recommendations">Award Recommendations</a>.</p>' +
                '<h3>Which Award Fits? A Quick Guide</h3>' +
                '<p>These are the rules of thumb most players use, taken from the order descriptions above. Your kingdom may have its own customs, so when in doubt ask your park officers.</p>' +
                '<ul>' +
                '<li><strong>Running the loaner gear, setting up and tearing down, helping at park day</strong> &mdash; service to the club: <strong>Order of the Rose</strong>.</li>' +
                '<li><strong>Teaching a workshop, running battlegames, quests or demonstrations</strong> &mdash; <strong>Order of the Smith</strong>.</li>' +
                '<li><strong>Going above and beyond in an office, or leading without one</strong> &mdash; <strong>Order of the Lion</strong>. Serving well in an elected office: <strong>Order of the Crown</strong>.</li>' +
                '<li><strong>Cooking, performance, painting, writing, role-playing</strong> &mdash; <strong>Order of the Dragon</strong>.</li>' +
                '<li><strong>Making weapons, armor, furniture, belts</strong> &mdash; <strong>Order of the Owl</strong>. <strong>Making garb</strong> &mdash; <strong>Order of the Garber</strong>.</li>' +
                '<li><strong>Fighting and tournaments</strong> &mdash; <strong>Order of the Warrior</strong>. <strong>Tactics and leading teams in battlegames</strong> &mdash; <strong>Order of Battle</strong>.</li>' +
                '<li>Something that fits none of these &mdash; choose a <strong>Custom Award</strong> or one of your kingdom\'s own awards, and explain it in the Reason box.</li>' +
                '</ul>' +
                '<h3>Class Master vs Masterhood</h3>' +
                '<p>These are two unrelated things that share a word. <strong>Class levels</strong> (1 to 6) come automatically from the attendance credits you earn playing a battlegame class (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>). A <strong>Masterhood</strong> such as Master Rose is a title the monarchy bestows after rank 10 of a ladder award. Players at the top class level (6) are informally called <em>class masters</em>, and the Class Masters/Paragons report lists them. Reaching level 6 does not give you a Masterhood, and a Masterhood does not change your class levels. The class-related honour you are <em>granted</em> is <strong>Paragon</strong>, which officers award to players who are an excellent example of their class.</p>' +
                '<h3>Kingdom &amp; Park Awards</h3>' +
                '<p>Many Amtgard kingdoms and parks have their own awards and orders that they grant based on kingdom traditions or governing documents. For example, the <strong>Order of the Mask</strong> is given for excellence in roleplaying while the <strong>Order of the Flame</strong> is given out to groups in recognition of collective service. Whether either one is a ranked ladder differs by kingdom: where a kingdom has set it up as a ladder, it shows ranks like any other ladder (and the Scrollery can print it); where it has not, it is a one-off recognition with no rank. The Ladder Awards group of the Award dropdown shows which applies to you. Do not confuse the <strong>Order of the Flame</strong> (an order given for service) with <strong>Knight of the Flame</strong> (a knighthood, see Knighthood above). They share a word but are unrelated awards. Check with your kingdom\'s governing documents (such as the Corpora) to learn more about what awards are available in your area.</p>' +
                '<p>Some kingdoms have <strong>ladder awards of their own</strong> &mdash; ranked orders that exist only in that kingdom. The ORK treats these exactly like the standard ladders: they have ranks, show the ranks a player already holds when you recommend or give them, and appear on the Ladder Award Grid. Where two kingdoms record the same ladder under different names, such as a principality and its parent kingdom, the grid shows them together.</p>' +
                '<h4>How Do I See Which Awards My Kingdom Uses?</h4>' +
                '<ul>' +
                '<li><strong>The recommendation form</strong> &mdash; While logged in, open any player\'s profile, click <strong>Recommend Award</strong> and open the <strong>Award</strong> dropdown. It is grouped (Ladder Awards, Knighthoods, Masterhoods, Paragons, Noble Titles, Associate Titles, Other) and lists the awards set up for <em>your</em> kingdom, including its own orders such as Flame or Mask if it has them. A short description of the selected award appears under the dropdown.</li>' +
                '<li><strong>Award Explorer</strong> &mdash; Lists awards actually given, and can be filtered to a kingdom. See <a href="#help/award-explorer" class="orkdoc-xref" data-doc="award-explorer">Award Explorer</a>.</li>' +
                '<li><strong>Your kingdom\'s governing documents</strong> &mdash; Criteria for each order are written there, not in the ORK.</li>' +
                '</ul>' +
                '<h3>Officer Role Awards &amp; Custom Awards</h3>' +
                '<p>When a player holds an official position (such as Champion, Prime Minister, or Sheriff), that role is recorded as an award for historical tracking. Officers do not have ranks. Kingdoms and parks can also create <strong>custom awards</strong> for one-time or unique recognitions outside the standard categories.</p>' +
                '<h3>Old records and odd dates</h3>' +
                '<p>Awards from the early years of the ORK were typed in by hand, imported from older systems, or carried over in bulk, so the history is not perfectly clean. Some entries have a blank or placeholder date, no recorded giver, or a rank that was guessed from a count of how many times someone was recognized. The ORK shows these gaps rather than hiding them; see <a href="#help/viewing-awards" class="orkdoc-xref" data-doc="viewing-awards">Viewing Your Awards</a> for what you will see and how to get a record corrected.</p>' +
                '<h3>Legends (In Memoriam)</h3>' +
                '<p>When a member of our community passes away, a kingdom officer can mark them as a <strong>Legend</strong> using the <strong>Legend Status</strong> card on their profile. Their profile becomes a memorial: an <strong>In Memoriam</strong> card shows the year they passed, their photo is softened to sepia, and by default a <strong>Memory Wall</strong> lets friends, family and fellow players leave a few words in remembrance.</p>' +
                '<p>A Legend\'s awards, titles, attendance and history stay exactly as they earned them. They can still be recommended for a posthumous award, and they stay on award and title lists with a Legend marker. They no longer appear in attendance searches or current-player lists, and their login is closed. Each kingdom\'s <strong>Hall of Legends</strong> is linked from the ORK home page and the kingdom\'s reports.</p>' +
                '<p>Marking someone a Legend asks for the <strong>Year of Passing</strong> and whether to open a Memory Wall. It also vacates any officer seats they held, removes their ORK permissions, and clears some forward-looking records tied to them; the officer sees a list of exactly what will be cleared before confirming. Awards, titles and attendance are never touched. Logged-in members can post a memory on the wall (up to 2,000 characters, and up to 3 per day), and officers can remove inappropriate ones. Officers can use <strong>Turn Off Memory Wall</strong> to hide the wall without deleting anything, and the pencil on the Legend Status card to correct the year. A Legend\'s email is never displayed.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Legend status is only for a player who has passed away in real life &mdash; not for a retired persona or a character. Kingdom officers and ORK admins can remove it with <strong>Remove Legend Status</strong> if it was set in error.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> The rank number on a ladder award shows how far along the ladder a player is. Order of the Rose 5 means the fifth step of the Rose ladder. How many recognitions or how much time sits behind each step differs by kingdom, and some old ranks were set from a count of past recognitions. Reaching the tenth rank is the gateway to Masterhood eligibility.</blockquote>' +
                '<h3>Does the ORK Enforce Eligibility?</h3>' +
                '<p>No. Phrases such as &ldquo;eligible after Master Rose&rdquo; or &ldquo;eligible after rank 10&rdquo; describe tradition and your kingdom\'s own rules. The ORK does not block a recommendation, and nothing in the ORK requires a Masterhood before a Knighthood (the recommendation form only stops you choosing a ladder rank the player already holds). Whether a recommendation is wise is for the monarchy to judge.</p>' +
                '<h3>Words Used Here</h3>' +
                '<ul>' +
                '<li><strong>Monarchy</strong> &mdash; the Monarch and the officer team of a park or kingdom who decide on awards. Anywhere this article says &ldquo;ask your officers&rdquo;, the officers are listed on your park\'s page and your kingdom\'s page.</li>' +
                '<li><strong>Corpora / governing documents</strong> &mdash; the written rules of a kingdom or park, including the criteria for its awards. The ORK does not hold or enforce them.</li>' +
                '<li><strong>ORK administrator</strong> &mdash; a person with site-wide access to the ORK, above any kingdom.</li>' +
                '<li><strong>Legend</strong> &mdash; a player who has passed away and whose profile is kept as a memorial (see Legends above).</li>' +
                '<li>More terms are in the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>.</li>' +
                '</ul>' +
                '<h3>See Also: Reports for Awards</h3>' +
                '<ul>' +
                '<li><strong>Ladder Award Grid</strong> &mdash; Under <strong>Reports</strong> on a kingdom or park page: every active player\'s rank in each ladder, which is the quickest way to see who in your park holds which ranks and who is close to their next one. See <a href="#help/smart-court" class="orkdoc-xref" data-doc="smart-court">Smart Court &amp; the Ladder Award Grid</a>. Your own ranks show as progress bars on your profile\'s Awards tab.</li>' +
                '<li><strong>Award Explorer</strong> &mdash; Search every award given. See <a href="#help/award-explorer" class="orkdoc-xref" data-doc="award-explorer">Award Explorer</a>.</li>' +
                '<li><strong>Award &amp; Specialty Reports</strong> &mdash; Class Masters/Paragons, custom awards and more. See <a href="#help/award-specialty-reports" class="orkdoc-xref" data-doc="award-specialty-reports">Award &amp; Specialty Reports</a>.</li>' +
                '</ul>'
            },
            {
              id: 'viewing-awards',
              audience: 'player',
              related: ['understanding-awards', 'print-my-scrolls', 'award-recommendations'],
              title: 'Viewing Your Awards',
              body: '<h2>Viewing Your Awards</h2>' +
                '<p>Every player\'s profile holds the record of their awards and honors, as complete as the ORK\'s history allows (see <em>When the history is incomplete</em> below). Awards are public: you can view any player\'s awards by visiting their profile page, even without logging in.</p>' +
                '<h3>Getting to Your Awards</h3>' +
                '<ol>' +
                '<li>Log in, then click your persona name in the top-right corner of the nav bar and choose <strong>View Profile</strong>. (See <a href="#help/viewing-profile" class="orkdoc-xref" data-doc="viewing-profile">Viewing Your Profile</a>.)</li>' +
                '<li>Your profile opens on <strong>My Amtgard</strong>. Click the <strong>Awards</strong> tab in the row of tabs, or click the <strong>Awards</strong> stat card below the header.</li>' +
                '</ol>' +
                '<h3>Awards Tab vs Titles Tab</h3>' +
                '<p>The <strong>Awards</strong> tab holds ladder awards (Order of the Rose, Smith, Lion and so on, each with a rank) and other awards such as custom and kingdom awards. The <strong>Titles</strong> tab holds titles, Masterhoods, knighthoods and officer roles. So an Order of the Rose 1st is on the Awards tab, while Warlord (a Masterhood) is on the Titles tab. Nothing is lost when an item is on the other tab; check both. See <a href="#help/understanding-awards" class="orkdoc-xref" data-doc="understanding-awards">Understanding Awards</a> for how each kind is earned.</p>' +
                '<h3>Awards Tab</h3>' +
                '<p>The <strong>Awards</strong> tab on a player profile lists the awards a player has received. Titles, Masterhoods, knighthoods and officer roles are on the separate <strong>Titles</strong> tab. Each row shows:</p>' +
                '<ul>' +
                '<li><strong>Award</strong> &mdash; the name of the award or order, with the base award in brackets when a kingdom or the officer used a custom name</li>' +
                '<li><strong>Rank</strong> &mdash; the rank level (for ladder awards)</li>' +
                '<li><strong>Date</strong> &mdash; when the award was given</li>' +
                '<li><strong>Given By</strong> &mdash; the officer or monarch who bestowed it</li>' +
                '<li><strong>Given At</strong> &mdash; the park or event where it was given</li>' +
                '<li><strong>Note</strong> &mdash; the reason or citation the officer chose to record</li>' +
                '<li><strong>Entered By</strong> &mdash; who put the record into the ORK, usually an officer; for a beltline title the players confirmed themselves, the one who sent the request</li>' +
                '</ul>' +
                '<p>You can sort the table by clicking any column header, and the list is paginated if there are many awards.</p>' +
                '<h3>When the history is incomplete</h3>' +
                '<p>The ORK has been around for a long time, and records from the early years were entered, imported and moved between systems several times. You may see:</p>' +
                '<ul>' +
                '<li><strong>A blank date</strong> &mdash; the original entry had no usable date.</li>' +
                '<li><strong>A blank Given By</strong>, or <em>(Unknown)</em> with a <strong>?</strong> on a squire, page or similar title &mdash; the giver was never recorded. The ORK does not guess.</li>' +
                '<li><strong>A <em>~</em> beside a ladder rank</strong>, and a warning triangle by the ladder progress bars &mdash; you have historically imported awards that have not been reconciled yet, so the progress bars may not match your true history. On your own profile, the <strong>View Historical Awards</strong> button opens the reconcile page where you can see them.</li>' +
                '<li><strong>Awards you remember that are missing</strong> &mdash; some were given at events or in kingdoms whose paperwork never reached the ORK.</li>' +
                '</ul>' +
                '<p>Officers who manage your record can fix these with the <strong>Reconcile Historical Awards</strong> tool, which turns old imported entries into proper awards with a real rank, date and giver.</p>' +
                '<h3>Returning After Years, or a Retired Persona</h3>' +
                '<p>If you played in the 2000s or 2010s, your awards and attendance from then are on your record unless they were never entered: the ORK does not delete a player\'s awards, titles or attendance when the persona goes quiet, and marking a persona <strong>Retired</strong> only changes its Status. A retired or inactive persona shows an <strong>Inactive</strong> badge in the profile header, and the awards are still there. To bring it back, ask an officer of your park to set <strong>Status</strong> to <strong>Visible</strong> in the Administrative section of your Update Account window (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>). If you cannot log in, see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>.</p>' +
                '<p>If awards or credits you remember are missing, they may never have reached the ORK, or they may sit on a second, duplicate record. Follow the steps below, and tell your officers about any old persona or account so it can be merged into one record.</p>' +
                '<h3>Getting a record corrected</h3>' +
                '<ol>' +
                '<li>Write down what is wrong: the award, the rank, the approximate date, who gave it, and where.</li>' +
                '<li>Contact an officer of your park or your kingdom (your Monarch or Prime Minister can point you to the right person). You cannot edit awards on your own profile. (A Squire, Man-at-Arms, Page or Apprentice title is the exception: you can add or end one yourself with <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>.)</li>' +
                '<li>If you have a scroll, photo, court report or someone who was there, offer it as proof. Officers decide what to change and the ORK keeps the edit history.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> An award that was given in error is revoked rather than erased, and shows up in the <strong>Revoked Awards</strong> or <strong>Revoked Titles</strong> section of the profile.</blockquote>' +
                '<h3>Award Details</h3>' +
                '<p>Click the info button (<strong>Award details</strong>) on any award to see more about it: the court it was given at, who conferred it, who made its scroll and regalia, whether its scroll has been printed with the Scrollery, and the recommendations behind it that you are allowed to see.</p>' +
                '<p>&ldquo;Allowed to see&rdquo; follows the same rules as the Recommendations tab. Your kingdom decides whether recommendations are visible to every logged-in player or only to the monarchy and the person who submitted them, and a <em>Monarchy Only</em> recommendation is never shown to the player it is about. A recommendation made anonymously never shows who made it. So you will not learn who recommended you unless the recommender chose to be named and your kingdom shows recommendations. The full table is in <a href="#help/award-recommendations" class="orkdoc-xref" data-doc="award-recommendations">Award Recommendations</a>.</p>' +
                '<h3>Printing Your Scrolls</h3>' +
                '<p>On your own profile, the Awards tab has a <strong>Print My Scrolls</strong> button for printing certificates of the awards on your record. See <a href="#help/print-my-scrolls" class="orkdoc-xref" data-doc="print-my-scrolls">Print My Scrolls</a>.</p>' +
                '<h3>Titles Tab</h3>' +
                '<p>Title-type awards (such as Lord, Baroness, Duke, or Knight) and Masterhoods (such as Warlord or Battlemaster) appear under a separate <strong>Titles</strong> tab. This gives a quick view of a player\'s peerage and noble standing. Beltline titles (Squire, Man-at-Arms, Page and Apprentice) are here too.</p>' +
                '<h3>Class Levels</h3>' +
                '<p>The <strong>Class Levels</strong> tab shows which Amtgard classes a player has earned credits in, along with their level in each class (1 to 6). A class where the player holds the <strong>Paragon</strong> award carries a Paragon badge. See <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A class &ldquo;Master&rdquo; (the top class level, from attendance credits) is not the same as a <strong>Masterhood</strong> such as Master Rose (an award, given by the monarchy after rank 10 of a ladder). One does not lead to the other. Paragon is a separate award that officers grant for being an excellent example of a class.</blockquote>' +
                '<h3>Knighthood Indicator</h3>' +
                '<p>Players who hold a knighthood (Knight of the Flame, Crown, Serpent, Sword, or Battle) have a belt icon displayed on their profile hero section, making their knightly status immediately visible. A Knight can choose which belt to show (or none) from the <strong>Icons</strong> tab of <a href="#help/design-my-profile" class="orkdoc-xref" data-doc="design-my-profile">Design My Profile</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you believe an award is missing from your profile, contact your park or kingdom officers. They can verify the record and add any missing entries.</blockquote>' +
                '<h3>See Also</h3>' +
                '<ul>' +
                '<li><a href="#help/understanding-awards" class="orkdoc-xref" data-doc="understanding-awards">Understanding Awards</a> &mdash; ladders, Masterhoods, knighthoods and titles, and what to recommend someone for.</li>' +
                '<li><a href="#help/smart-court" class="orkdoc-xref" data-doc="smart-court">Smart Court &amp; the Ladder Award Grid</a> &mdash; see who in your park or kingdom holds which ladder ranks.</li>' +
                '<li><a href="#help/award-explorer" class="orkdoc-xref" data-doc="award-explorer">Award Explorer</a> and <a href="#help/award-specialty-reports" class="orkdoc-xref" data-doc="award-specialty-reports">Award &amp; Specialty Reports</a> &mdash; search every award given.</li>' +
                '<li><a href="#help/award-recommendations" class="orkdoc-xref" data-doc="award-recommendations">Award Recommendations</a> &mdash; who sees a recommendation and how to follow one up.</li>' +
                '</ul>'
            },
            {
              id: 'giving-awards',
              officer: true,
              audience: 'officer',
              related: ['court-planner', 'award-recommendations', 'officer-scroll-printing', 'custom-titles'],
              title: 'Giving Awards',
              body: '<h2>Giving Awards</h2>' +
                '<p>Officers with the appropriate authority can give awards to players through the ORK. This is typically done by Monarchs, Regents, and other kingdom or park leaders.</p>' +
                '<h3>Which Tool Should I Use?</h3>' +
                '<table>' +
                '<thead><tr><th>You want to&hellip;</th><th>Use</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>Record one award, or fix up a few, any time</td><td>The <strong>Enter Awards</strong> button (kingdom or park page header) or <strong>Add Award</strong> on the player&rsquo;s profile. They are the same form.</td></tr>' +
                '<tr><td>Hold a court with many awards, work from recommendations, print an order of court</td><td>The <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a></td></tr>' +
                '<tr><td>See who is due their next rank on a ladder, then plan from that</td><td><a href="#help/smart-court" class="orkdoc-xref" data-doc="smart-court">Smart Court</a> on the Ladder Award Grid</td></tr>' +
                '</tbody></table>' +
                '<p>For a court weekend the Court Planner is the safer choice, because nothing is written to anyone&rsquo;s record until you press <strong>Complete Court</strong>. Entering awards one at a time writes each one the moment you save it.</p>' +
                '<h3>If You Are a Park Monarch</h3>' +
                '<p>Yes, a park Monarch, Regent or Prime Minister (or a park editor) can use the Court Planner. Open your <em>park</em> page, then <strong>Admin Tasks</strong> &rarr; <strong>Court Planner</strong>. A court planned there is a <strong>Local Court</strong>: the park gives the awards. A <strong>Kingdom Court</strong> held at a park is the exception, and only kingdom officers can grant it.</p>' +
                '<ol>' +
                  '<li>Click <strong>Plan a Court</strong>, name it, set the date, and open it.</li>' +
                  '<li>Add lines with <strong>Add from Recs</strong> or <strong>+ Award</strong>, then <strong>Publish</strong> and choose how you will run it.</li>' +
                  '<li>Mark each line <strong>Grant</strong> or <strong>Skip</strong> as it happens (or record afterwards), then press <strong>Complete Court</strong>.</li>' +
                '</ol>' +
                '<p><strong>Where it shows:</strong> nothing is written to a player&rsquo;s record while the court is Draft or Published. At <strong>Complete Court</strong> every granted line is written at once and appears in the player&rsquo;s <strong>Awards</strong> list like any other award. Entering awards one at a time (Enter Awards or Add Award) writes each the moment you save, with no Draft stage, no printed order and no undo short of revoking or editing the entry. Complete Court cannot be undone; corrections are made on each player&rsquo;s record afterwards.</p>' +
                '<h3>Accessing the Award Form</h3>' +
                '<p>You have three ways in, all giving the same kind of award:</p>' +
                '<ul>' +
                '<li>The <strong>Enter Awards</strong> button in the hero header of a kingdom or park page. It opens an <strong>Add Award</strong> window; you choose the player inside it. The park header&rsquo;s button is the same form, with your park pre-filled in <strong>Given At</strong>.</li>' +
                '<li><strong>Add Award</strong> on a player&rsquo;s own profile, where the player is already chosen.</li>' +
                '<li>The <strong>Enter Awards</strong> quick link on a kingdom page, which opens an older full-page <strong>Awards</strong> form. It is still shipped, not removed, and behaves the same: it also gives no duplicate warning. Prefer the Enter Awards window, which shows held ranks in green.</li>' +
                '</ul>' +
                '<p>You only see these if you have the authority to give awards (see Who Can Give What below).</p>' +
                '<h3>Filling Out the Form</h3>' +
                '<ol>' +
                '<li><strong>Award type</strong> &mdash; At the top of the kingdom and park window, pick <strong>Awards</strong>, <strong>Officer Titles</strong>, <strong>Achievement Titles</strong> or <strong>Associations</strong>. The list below changes to match.</li>' +
                '<li><strong>Player</strong> &mdash; Start typing a persona name (two letters or more) and pick the player from the list. Inactive players are marked <em>(Inactive)</em> and Legends are tagged; both can still be picked. Not needed on a player&rsquo;s own profile, where the player is already chosen.</li>' +
                '<li><strong>Award</strong> &mdash; Choose from the dropdown. It lists <em>your recipient&rsquo;s kingdom&rsquo;s</em> awards, grouped as Ladder Awards, Knighthoods, Masterhoods, Paragons, Noble Titles, Associate Titles and Other. Select <strong>Custom Award</strong> (or <strong>Custom Title</strong>) to type a name of your own; a Custom Title can also be set as an <strong>Alias of</strong> a standard title so it counts for belts and reports.</li>' +
                '<li><strong>Rank</strong> &mdash; For ladder awards a row of numbered buttons appears (1 to 10; the Zodiac ladder goes to 12). Ranks the player already holds are shown green, and the form pre-selects their <em>next</em> rank. Click a different number to change it. It is not shown for awards without ranks.</li>' +
                '<li><strong>Date</strong> &mdash; The date the award was given.</li>' +
                '<li><strong>Given By</strong> &mdash; Who conferred it. It does <em>not</em> have to be you. Click the field and your kingdom and park Monarchs and Regents appear as quick-pick buttons; or type to search for any other player (a Knight taking a Squire, for example, or a visiting Monarch).</li>' +
                '<li><strong>Given At</strong> &mdash; Where it was given: a park, a kingdom or an event, found with the search box. The box starts filled with your own park or kingdom.</li>' +
                '<li><strong>Note</strong> &mdash; An optional note describing what the award was given for. It is shown on the player&rsquo;s Awards tab.</li>' +
                '</ol>' +
                '<h3>Examples: Given By and Given At</h3>' +
                '<table>' +
                '<thead><tr><th>Situation</th><th>Given By</th><th>Given At</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>Park Monarch gives a Rose at Tuesday park day</td><td>The park Monarch (use the quick-pick button)</td><td>Your park (already filled in)</td></tr>' +
                '<tr><td>Kingdom Monarch gives an award at a campout court</td><td>The kingdom Monarch</td><td>Search for the <em>event</em> and pick it</td></tr>' +
                '<tr><td>A visiting Knight takes a Squire at a park day</td><td>The Knight (search for them)</td><td>Your park</td></tr>' +
                '</tbody></table>' +
                '<h3>Who Can Give What</h3>' +
                '<p>To give an award you need Create-level authority over the <em>recipient\'s home park</em>, either directly or through the kingdom. In practice that is the park or kingdom Monarch, Regent and Prime Minister. The <strong>Enter Awards</strong> button on a kingdom page appears only to people who can manage that kingdom. The award list you see is the recipient\'s kingdom\'s list, so kingdom-specific awards, aliases and ladders appear for that kingdom\'s players. For a list of many awards at once, use the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> instead of entering them one by one.</p>' +
                '<h3>Park Awards Versus Kingdom Awards</h3>' +
                '<p>The ORK keeps <strong>one award list per kingdom</strong>, not a separate list for each park. Park officers and kingdom officers pick from the same dropdown. What your park is <em>allowed</em> to give is therefore a rule of your kingdom (its Corpora and its Monarch&rsquo;s policy), not something the form enforces. For example, a kingdom may say that only the kingdom gives Knighthoods or ranks above a certain level. The ORK will let anyone with Create access save any award in the list, so ask your kingdom Monarch or Prime Minister for the rules before your first court.</p>' +
                '<ul>' +
                '<li><strong>Find your kingdom&rsquo;s list</strong> &mdash; open the <strong>Award</strong> dropdown in the Add Award window. It shows exactly the list for the recipient&rsquo;s kingdom, including kingdom-specific awards and ladders and any local names (aliases). Officers with kingdom access can also read and edit it in the <strong>Awards</strong> panel of the Kingdom Administration modal (see <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a>).</li>' +
                '<li><strong>Reign Limit and Month Limit</strong> &mdash; a kingdom can record these on an award as a guide (for example, how many may be given per reign). The Add Award form shows no warning and does not stop you from going past them, so keep count yourself or ask the Prime Minister.</li>' +
                '<li><strong>Local versus Kingdom courts</strong> &mdash; in the Court Planner a court can be a <em>Local Court</em> or a <em>Kingdom Court</em>, which decides whether the awards are given by the park or by the kingdom (see <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>).</li>' +
                '</ul>' +
                '<h3>Required Fields</h3>' +
                '<p>These fields are required to submit an award:</p>' +
                '<ul>' +
                '<li>The <strong>Award</strong> selection</li>' +
                '<li>The <strong>Given To</strong> recipient</li>' +
                '<li>The <strong>Date</strong></li>' +
                '<li>The <strong>Given By</strong> officer</li>' +
                '<li>The <strong>Given At</strong> location</li>' +
                '</ul>' +
                '<h3>Saving: Choose What Happens Next</h3>' +
                '<p>In the Enter Awards window on a kingdom or park page, four buttons sit under <strong>Save this award and&hellip;</strong> Each one saves the award; they differ in what the window does afterwards. They stay gray until the required fields are filled in.</p>' +
                '<table><thead><tr><th>Button</th><th>After saving</th><th>Use it to</th></tr></thead><tbody>' +
                '<tr><td><strong>Add Next Rank</strong></td><td>Keeps everything, moves the rank up by one and clears the note</td><td>Enter several ranks of one ladder for one player, such as catching up old records. Available only for ladder awards below their top rank.</td></tr>' +
                '<tr><td><strong>Add More Awards</strong></td><td>Keeps the player, giver, date and place; clears the award, rank and note</td><td>Give the same player a different award</td></tr>' +
                '<tr><td><strong>Go to New Player</strong></td><td>Keeps the giver, date and place; clears the player, award, rank and note</td><td>Work down a court list</td></tr>' +
                '<tr><td><strong>Save and Close</strong></td><td>Closes the window</td><td>Finish up</td></tr>' +
                '</tbody></table>' +
                '<p><strong>Close Without Saving</strong> closes the window and does not save what is in the form. Awards you already saved stay saved.</p>' +
                '<p>When the window stays open you will see &ldquo;Award saved!&rdquo;. If the award is one the Scrollery can print, a print button also appears in the footer, so use one of the first three buttons rather than <strong>Save and Close</strong> when you want to print its scroll right away. On a player&rsquo;s own profile the window has a single <strong>Add Award</strong> button instead.</p>' +
                '<h3>Check That It Saved</h3>' +
                '<p>An award is written to the player&rsquo;s record the moment you save it; there is no waiting period. To confirm, open the player&rsquo;s profile (reload it if it was already open): ladder and other awards are on the <strong>Awards</strong> tab, and titles, Masterhoods, knighthoods and officer roles are on the <strong>Titles</strong> tab. See <a href="#help/viewing-awards" class="orkdoc-xref" data-doc="viewing-awards">Viewing Your Awards</a> for what each column means. If something is wrong, jump to <em>Fixing a Mistake</em> below.</p>' +
                '<h3>Duplicates: Does the ORK Stop Me?</h3>' +
                '<p>No. The Enter Awards and Add Award forms do <strong>not</strong> refuse or warn about an award the player already holds. The only help is on the Rank buttons, where ranks already earned are green and the next rank is pre-selected. Save the same award and rank twice and the player gets two records. Before you enter a batch, open the player&rsquo;s profile (or the <a href="#help/smart-court" class="orkdoc-xref" data-doc="smart-court">Ladder Award Grid</a>) and look at what they already have. If you do create a duplicate, revoke or delete one of them.</p>' +
                '<h3>Beltline Titles Players Record Themselves</h3>' +
                '<p>Players can record a Squire, Man-at-Arms, Page or Apprentice title without an officer: one of them sends a request from <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a> and the other confirms it. You can still enter these from the <strong>Associations</strong> list, and you need to when a player cannot use My Beltline. Examples are a sponsor with no Knight, Squire, Man-at-Arms or Paragon award on record, a player who cannot sign in, or a Noble&rsquo;s Page. Set <strong>Given By</strong> to the person who took them, or the title will not appear in the right beltline. Look at the player&rsquo;s <strong>Titles</strong> tab first, because the players may already have recorded it.</p>' +
                '<h3>Giving Many Awards at Once</h3>' +
                '<p>For more than a handful, use the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> (or build the list from <a href="#help/smart-court" class="orkdoc-xref" data-doc="smart-court">Smart Court</a>). You list the awards first, run or print the court, then press <strong>Complete Court</strong>, which writes everything in one step and links the recommendations it fulfils. Nothing reaches a player&rsquo;s record before that, so you can reorder, correct and drop lines freely beforehand. A line is also less likely to be entered twice, because Smart Court shows a crown on a player who already has a line for that ladder on another open court.</p>' +
                '<h3>Public Comments &amp; Internal Notes</h3>' +
                '<p>Awards given through the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> carry two kinds of text, kept visibly apart so private notes are never published by mistake:</p>' +
                '<ul>' +
                '<li><strong>Public Comment</strong> (green box, megaphone icon) &mdash; the citation, published on the public Court Report.</li>' +
                '<li><strong>Internal Notes</strong> (yellow box, eye-slash icon) &mdash; private notes for the monarchy, never published.</li>' +
                '</ul>' +
                '<p>Once the court is complete, officers who could manage that court can still find its internal note in the award\'s <strong>Award details</strong> on the player\'s profile, under <strong>Officer Only</strong> (&ldquo;Internal Notes from Court Plan&rdquo;). The recipient never sees it. A <strong>Monarchy Only</strong> recommendation\'s reason is never printed or published.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> You must be logged in and have officer-level authority for the relevant kingdom or park to give awards.</blockquote>' +
                '<h3>Fixing a Mistake: Editing an Award</h3>' +
                '<p>Wrong rank, date, giver, place or note? You can correct it without removing the award:</p>' +
                '<ol>' +
                '<li>Open the player&rsquo;s profile and find the row on the <strong>Awards</strong> or <strong>Titles</strong> tab.</li>' +
                '<li>Click the <strong>pencil</strong> (<strong>Edit award</strong>) at the end of the row. You will not see it on your own profile.</li>' +
                '<li>In the <strong>Edit Award</strong> window change the <strong>Rank</strong>, <strong>Date</strong>, <strong>Given By</strong>, <strong>Given At</strong> or <strong>Note</strong> (for a custom award or title, also its name).</li>' +
                '<li>Click <strong>Save Changes</strong>.</li>' +
                '</ol>' +
                '<p>You cannot change <em>which</em> award it is, and you cannot change the player. If you picked the wrong award or the wrong player, revoke the entry (below) and enter the right one. The edit is written to the Audit Log, so officers can see what changed.</p>' +
                '<h3>Revoking &amp; Reactivating</h3>' +
                '<p>Officers can revoke an award or title that was granted in error using the revoke (ban) button on the entry. (The trash button beside it, <strong>Delete award</strong>, removes the record outright and cannot be undone, though the deletion is written to the Audit Log. Prefer Revoke, which keeps a trace on the profile.) Revoked entries don\'t disappear &mdash; they move into a <strong>Revoked Awards</strong> or <strong>Revoked Titles</strong> section on the player\'s profile, where you can see when each was revoked and by whom.</p>' +
                '<p>If a revocation was a mistake, an officer can put it back:</p>' +
                '<ol>' +
                '<li><strong>Revoked Awards</strong> or <strong>Revoked Titles</strong> &mdash; find the entry in that section of the player\'s profile.</li>' +
                '<li><strong>Reactivate</strong> &mdash; click it next to the entry to restore it to the player\'s active awards or titles.</li>' +
                '</ol>' +
                '<p>A beltline title that the players ended themselves is in <strong>Revoked Titles</strong> on the associate&rsquo;s profile. The <strong>Reason</strong> reads <em>Relinquished by recipient</em> or <em>Released by sponsor</em>, and <strong>Revoked By</strong> names the player who ended it. That is a choice, not an error, so reactivate it only if they ask.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Revoke and Reactivate require officer-level authority for the relevant kingdom or park.</blockquote>'
            },
            {
              id: 'award-recommendations',
              audience: 'player',
              related: ['recommendations-manager', 'giving-awards', 'court-planner'],
              title: 'Award Recommendations',
              body: '<h2>Award Recommendations</h2>' +
                '<p>Any logged-in player can recommend another player for an award. Recommendations let the community highlight outstanding contributions and bring them to the attention of officers who can grant awards.</p>' +
                '<h3>How to Recommend an Award</h3>' +
                '<ol>' +
                '<li>Visit the profile of the player you want to recommend.</li>' +
                '<li>Click the <strong>Recommend Award</strong> button in their profile header (it reads <strong>Recommend Posthumous Award</strong> on a Legend\'s profile; or <strong>Recommend an Award</strong> on the Recommendations tab).</li>' +
                '<li>In the recommendation form, fill in:' +
                '<ul>' +
                '<li><strong>Award</strong> &mdash; Select the award you are recommending from the dropdown (required). A short description of the selected award appears below it.</li>' +
                '<li><strong>Rank</strong> &mdash; Appears only after you choose a ladder award (Order of the Rose and so on), and is not used for other awards. For a ladder award it is optional: the form needs only the Award and the Reason to submit, but an officer reading a rank-less ladder recommendation has to guess the step, so pick the rank you are recommending whenever you can. Ranks already earned are shown in green, and you may suggest a rank higher than their next one if you believe they have achieved it.</li>' +
                '<li><strong>Reason</strong> &mdash; Required. A written explanation of why this player deserves the award, up to 400 characters. Be specific about their contributions.</li>' +
                '<li><strong>Submit Anonymously</strong> &mdash; Optional. Tick it to keep your name off the recommendation. Everyone, including the player and the officer who grants it, sees &ldquo;Anonymous&rdquo; in place of your name; the one exception is an ORK administrator, who can still see it.</li>' +
                '<li><strong>Monarchy Only</strong> &mdash; Officers only: you will not see this checkbox unless you are an officer of the player\'s park or kingdom. It keeps the recommendation away from the player and other players (details under <em>Acting on Recommendations (Officers)</em> below).</li>' +
                '</ul></li>' +
                '<li>Click <strong>Submit Recommendation</strong>.</li>' +
                '</ol>' +
                '<p>When an award you recommended or seconded is granted, a notice appears in the <strong>Notifications</strong> card on your own profile.</p>' +
                '<p>The form checks your selection against what the player has already earned. If you pick a ladder rank they already hold, the form tells you to choose a higher rank and will not submit until you do. If you pick a peerage or other title they already hold, you get a warning but can still submit.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Not sure which award to choose? The Award dropdown lists your own kingdom\'s awards and is grouped (Ladder Awards, Knighthoods, Masterhoods, Paragons, Noble Titles, Associate Titles, Other). See <a href="#help/understanding-awards" class="orkdoc-xref" data-doc="understanding-awards">Understanding Awards</a> for a quick guide to which award fits which contribution.</blockquote>' +
                '<h3>Where Your Recommendation Goes</h3>' +
                '<p>There is no hand-off. A recommendation is attached to the <em>player it is about</em>, and nothing has to be forwarded. It appears on:</p>' +
                '<ul>' +
                '<li>that player\'s own <strong>Recommendations</strong> tab;</li>' +
                '<li>the Recommendations tab of the kingdom and the park the player belongs to, which is how park and kingdom officers see it. A park Monarch sees recommendations for players of their park, and the kingdom officers see the recommendations for the whole kingdom, so a recommendation made at park level is visible to the kingdom as well.</li>' +
                '</ul>' +
                '<p>Officers decide what to do. They can grant it, add it to a court, snooze it until the next monarchy, dismiss it, or (for a kingdom) <em>pass it down</em> to the park to handle. A recommendation passed down by the kingdom shows to park officers under <strong>Delegated by the Kingdom</strong> on the park page. How an officer decides is up to your kingdom; the ORK does not apply a rule. See <a href="#help/recommendations-manager" class="orkdoc-xref" data-doc="recommendations-manager">Recommendations Manager</a>.</p>' +
                '<h3>Who Sees a Recommendation?</h3>' +
                '<p>Your kingdom chooses one setting, <strong>Recommendation Visibility</strong>, which is <strong>Public</strong> unless the kingdom changes it. Public means every logged-in player can see recommendations (never visitors who are not logged in). Private means only the monarchy and the person who submitted a recommendation can see it. Officers who can administer the kingdom set it under <strong>Configuration</strong> in the kingdom\'s admin panel, in a field labelled <strong>Recommendation Visibility</strong>. If your kingdom is Private, the Recommendations tab tells you that recommendations are hidden by administrative settings, and that you may still submit recommendations and view ones you submitted. You can always ask your kingdom officers which setting is in use.</p>' +
                '<table><thead><tr><th>Who is looking</th><th>Normal recommendation</th><th>Anonymous recommendation</th><th>Monarchy Only recommendation</th></tr></thead><tbody>' +
                '<tr><td>You, the recommender</td><td>Yes, always</td><td>Yes (your own)</td><td>Yes, you can see one you submitted</td></tr>' +
                '<tr><td>The player recommended</td><td>Yes, if the kingdom is Public</td><td>Yes, but your name is shown as Anonymous</td><td>Never</td></tr>' +
                '<tr><td>Other logged-in players</td><td>Yes, if the kingdom is Public</td><td>Yes, shown as Anonymous</td><td>No</td></tr>' +
                '<tr><td>Visitors not logged in</td><td>No</td><td>No</td><td>No</td></tr>' +
                '<tr><td>Officers who manage that player</td><td>Yes</td><td>Yes, but your name is shown as Anonymous</td><td>Park officers see park-level ones, kingdom officers see all</td></tr>' +
                '</tbody></table>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The ORK does not tell an ordinary officer who posted an anonymous recommendation. ORK administrators can see it.</blockquote>' +
                '<h3>Following Up on Your Recommendation</h3>' +
                '<p>There is no single &ldquo;my recommendations&rdquo; page. To check on one you made:</p>' +
                '<ol>' +
                '<li>Open the profile of the player you recommended and click the <strong>Recommendations</strong> tab. You can always see recommendations you submitted yourself, even when your kingdom keeps recommendations private. Each row shows the award, rank, date and reason, and anyone who seconded it is listed under the row with a count badge.</li>' +
                '<li>Or open your kingdom\'s or park\'s <strong>Recommendations</strong> tab (on the kingdom or park page), which lists open recommendations across everyone there.</li>' +
                '<li>When it is <strong>granted</strong>, you get a notice in the <strong>Notifications</strong> card of your My Amtgard dashboard. Granted recommendations are recorded as granted and linked to the award that was given.</li>' +
                '</ol>' +
                '<p>A recommendation that officers <strong>dismiss</strong>, <strong>snooze</strong> until the next monarchy, or <strong>delete</strong> is closed or set aside without any notice to you, and players see a snoozed one as an ordinary row. An open row on the Recommendations tab means it is still waiting. If you cannot find it, it was granted, dismissed or deleted: ask your park or kingdom officers. Anyone who recommended can withdraw their own by deleting it.</p>' +
                '<h3>Viewing Recommendations</h3>' +
                '<p>Recommendations appear on the player\'s profile under the <strong>Recommendations</strong> tab. The tab shows a count of open recommendations. Each entry displays the award name, recommended rank, date, who recommended it, and the reason given.</p>' +
                '<p>Recommendations are for logged-in players only. Visitors who are not logged in see &ldquo;Log in to see recommendations.&rdquo; on profiles and on kingdom and park Recommendations tabs. Once you are logged in, whether you can see everyone\'s recommendations or only your own depends on your kingdom\'s visibility setting &mdash; you can always see your own.</p>' +
                '<h3>Seconding a Recommendation</h3>' +
                '<p>If you agree with someone else\'s recommendation, you can <strong>second</strong> it &mdash; an endorsement that tells the awarding officer the community is behind it. Seconds work the same way on a player\'s profile and on the Kingdom and Park recommendation lists, and they update right on the page without a reload.</p>' +
                '<ol>' +
                '<li>Find the recommendation you want to support and click the <strong>+</strong> (Second) button in its row.</li>' +
                '<li>In the <strong>Second this Recommendation</strong> window, you may add optional <strong>Supporting Notes</strong> &mdash; anything you\'d like the awarding officer to know about why you support it.</li>' +
                '<li>Save. Your name is added to the recommendation as a supporter, and a running count of seconds appears beside the recommendation.</li>' +
                '</ol>' +
                '<p>Each second is listed under the recommendation with the supporter\'s name and their note (or &ldquo;no comment&rdquo; if they didn\'t add one). Long notes are shortened with a link to expand them, and hovering the seconds badge shows how many supporters there are.</p>' +
                '<h3>Editing &amp; Withdrawing</h3>' +
                '<ul>' +
                '<li><strong>Edit your reason</strong> &mdash; The person who created a recommendation can update its wording. Look for the pencil button next to the reason text.</li>' +
                '<li><strong>Edit your note</strong> &mdash; If you\'ve seconded a recommendation, you can change your supporting note at any time using the pencil button on your second.</li>' +
                '<li><strong>Withdraw your second</strong> &mdash; Use the &times; button on your second to remove it. Officers with recommendation authority can also remove a second left by someone else.</li>' +
                '</ul>' +
                '<h3>Acting on Recommendations (Officers)</h3>' +
                '<p><strong>Monarchy Only:</strong> the checkbox appears only for park and kingdom officers, and only on players of their own park or kingdom (a park Monarch, Regent or Prime Minister sees it on players of their own park). Only officers will see such a recommendation; the player will not, and its reason is never printed or published. A park officer\'s Monarchy Only recommendation can be seen by park and kingdom officers; a kingdom officer\'s can be limited to kingdom officers only.</p>' +
                '<p>Kingdom and park officers with the appropriate authority see additional actions next to each recommendation:</p>' +
                '<ul>' +
                '<li><strong>Grant</strong> &mdash; Approve the recommendation and create the actual award record for the player. A granted recommendation is recorded as granted (not dismissed), links to its award, and cannot be granted twice.</li>' +
                '<li><strong>Delete</strong> &mdash; Remove the recommendation if it is not appropriate or has already been addressed.</li>' +
                '</ul>' +
                '<p>The original recommender and the player being recommended can also delete a recommendation.</p>' +
                '<p>To work the whole queue at once &mdash; grant, add to a court, pass down to a park, snooze until the next monarchy, or dismiss &mdash; click <strong>Manage Recs</strong> on the kingdom or park Recommendations tab. See <a href="#help/recommendations-manager" class="orkdoc-xref" data-doc="recommendations-manager">Recommendations Manager</a>. Officers see a <strong>snoozed</strong> marker on recommendations set aside until the next monarchy; other players see those as ordinary rows. On a park page, recommendations the kingdom has passed down appear under <strong>Delegated by the Kingdom</strong>.</p>' +
                '<h3>Deleted Recommendations</h3>' +
                '<p>Officers can bring back a recommendation that was deleted in error from the Kingdom and Park recommendation lists:</p>' +
                '<ol>' +
                '<li><strong>Show Deleted Recommendations</strong> &mdash; expand this panel below the main list. It shows recommendations that were removed, including when each was deleted and by whom.</li>' +
                '<li><strong>Search</strong> &mdash; narrow the list by player, award, notes, or actor.</li>' +
                '<li><strong>Restore</strong> &mdash; click it on the entry to return it to the active list.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> When writing a recommendation reason &mdash; or a supporting note when you second one &mdash; include specific examples such as events attended, projects completed, or contributions made. This helps officers make informed decisions.</blockquote>'
            },
            {
              id: 'custom-titles',
              officer: true,
              audience: 'player',
              related: ['understanding-awards', 'giving-awards', 'viewing-awards'],
              title: 'Custom Titles',
              body: '<h2>Custom Titles</h2>' +
                '<h3>If You Are a Player</h3>' +
                '<p>This article is for everyone: players first, then officers who grant titles. (&ldquo;Alias&rdquo; and &ldquo;belt&rdquo; only matter to officers and are explained below.)</p>' +
                '<p>A Custom Title is a special honor your kingdom or park gives that is not one of the standard ORK awards. Apart from a beltline title (below), you cannot create or claim one yourself, and it does not come attached to another award. An officer grants it to you, usually at court. If you think someone deserves one, submit a recommendation (see <a href="#help/award-recommendations" class="orkdoc-xref" data-doc="award-recommendations">Award Recommendations</a>) or ask your park or kingdom officers. Once granted, it appears on the Titles tab of your profile (a Custom Award, by contrast, appears on the Awards tab).</p>' +
                '<p><strong>The exception is your beltline.</strong> When you add a peer or an associate in <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>, you can write in your own title, such as Valkyrie-at-Arms, and choose the rank it counts as. The other person confirms it, and no officer is needed.</p>' +
                '<h3>If You Are an Officer: No Setup Needed</h3>' +
                '<p>There is no list of Custom Titles to create ahead of time and no separate button for it. The title exists once you grant it: pick <strong>Custom Title</strong> in the <strong>Add Award</strong> window and type its name. It takes the same authority as granting any other award &mdash; in practice the Monarch, Regent or Prime Minister (see <a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>). The steps are under <strong>Granting a Custom Title</strong> below.</p>' +
                '<p>A <strong>Custom Title</strong> is a title you name yourself when you grant it, for an honor beyond the standard awards and peerages built into the ORK &mdash; a special order, a ceremonial rank, or a name unique to your realm. The name is free text, up to 64 characters, typed fresh on each grant, and the honor stays on the player\'s profile like any other.</p>' +
                '<h3>Granting a Custom Title</h3>' +
                '<ol>' +
                '<li>Open the <strong>Add Award</strong> window from the player\'s profile and choose <strong>Custom Title</strong> from the <strong>Award</strong> list (it sits in the <strong>Custom</strong> group, beside <strong>Custom Award</strong>). The window opens on the <strong>Awards</strong> tab, where it appears. It is also listed at the very top of the <strong>Achievement Titles</strong> tab. It does not appear under <strong>Officer Titles</strong> or <strong>Associations</strong>.</li>' +
                '<li>Type the name in the custom name field that appears.</li>' +
                '<li>Optionally pick <strong>Alias of</strong> (see below), then fill in the date and reason and save.</li>' +
                '</ol>' +
                '<h3>How a Custom Title Differs from a Custom Award</h3>' +
                '<p>The ORK has long supported <strong>Custom Awards</strong> for one-off honors. A Custom Title is the title-flavored version of that idea: it is meant for names and ranks rather than a thing a player was thanked for, and it can optionally be linked to a standard peerage or award so the ORK treats it as equivalent. A plain Custom Award cannot be aliased.</p>' +
                '<h3>Aliasing a Custom Title</h3>' +
                '<p>When an officer grants a Custom Title, they can choose to <strong>alias</strong> it to a standard award or peerage. Aliasing makes the Custom Title <em>count as</em> that core award for relationships such as belts and for reports. For example, a kingdom-specific knightly title aliased to a Knight peerage will be recognized as that knighthood throughout the ORK.</p>' +
                '<ul>' +
                '<li><strong>Alias of</strong> &mdash; an optional choice, organized into a <em>Peerage Ladder</em> group and an <em>Other Titles</em> group.</li>' +
                '<li>Leave it set to <em>None</em> for a purely decorative title with no equivalency.</li>' +
                '</ul>' +
                '<h3>How Aliased Titles Appear</h3>' +
                '<p>On a player\'s profile, an aliased Custom Title shows an &ldquo;aka&rdquo; line beneath it naming the standard award it stands in for, so everyone can see both the local name and what it equates to. If a Custom Title is aliased to a Knight peerage, the player also receives the matching belt treatment, exactly as if they held the standard knighthood.</p>' +
                '<h3>Turning a Custom Award into a Custom Title</h3>' +
                '<p>Officers can reconcile an existing entry when editing it. In the edit-award window, a <strong>Type</strong> choice lets you switch a custom entry between <strong>Custom Award</strong> and <strong>Custom Title</strong>. Choosing Custom Title reveals the <strong>Alias of</strong> dropdown so you can link it to a standard peerage or award at the same time. This is handy for cleaning up older records so a long-standing local honor finally counts the way it should.</p>' +
                '<h3>Printing Custom Titles and Awards</h3>' +
                '<p>Custom Titles and Custom Awards print in the <a href="#help/scrollery" class="orkdoc-xref" data-doc="scrollery">Scrollery</a> on a composed scroll. A name typed as free text is checked first: names that read as a knighthood, masterhood, paragon, associate or noble title, or an office (for example anything containing &ldquo;Knight&rdquo;, &ldquo;Master&rdquo;, &ldquo;Baron&rdquo; or &ldquo;Monarch&rdquo;) are not printed, because those honors are left to a scribe. If a custom entry has no Print button, its name is the likely reason. Leaving the name as the bare placeholder (&ldquo;Custom Title&rdquo;) prints with no title line.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> An alias to a Knight peerage gives the player the matching belt on their profile, exactly as if they held the real knighthood. Only alias when the honor really is that knighthood.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Reach for an alias whenever a local title is meant to be the &ldquo;same thing&rdquo; as a standard one &mdash; that\'s what keeps belts, peerage counts, and reports accurate. Use an unaliased Custom Title for purely ceremonial names that shouldn\'t affect any of that.</blockquote>'
            },
            {
              id: 'my-beltline',
              title: 'My Beltline: Peers & Associates',
              audience: 'player',
              since: '3.5.9',
              related: ['beltline-explorers', 'understanding-awards', 'custom-titles', 'viewing-profile'],
              body: '<h2>My Beltline: Peers &amp; Associates</h2>' +
                '<p>Your beltline is the chain of who took whom: a Knight and their Squires, a Paragon and their Apprentices, and so on. The <strong>My Beltline</strong> card lets you record those associations yourself. One of you sends a request, the other confirms it, and no officer is needed.</p>' +
                '<h3>Where to Find It</h3>' +
                '<p>Open your own profile. The card is on the <strong>My Amtgard</strong> tab, and only you can see it. It has two columns:</p>' +
                '<ul>' +
                '<li><strong>My Peers</strong> &mdash; the people who took you (you are their Squire, Page and so on).</li>' +
                '<li><strong>My Associates</strong> &mdash; the people you took.</li>' +
                '</ul>' +
                '<h3>Who Can Take Whom</h3>' +
                '<p>The person doing the taking must already hold the matching award on their ORK record:</p>' +
                '<table><thead><tr><th>They hold</th><th>They can take</th></tr></thead><tbody>' +
                '<tr><td>Knight</td><td>Squire, Man-at-Arms, Page</td></tr>' +
                '<tr><td>Squire</td><td>Man-at-Arms, Page</td></tr>' +
                '<tr><td>Man-at-Arms</td><td>Page</td></tr>' +
                '<tr><td>Paragon</td><td>Apprentice</td></tr>' +
                '</tbody></table>' +
                '<p>The card and some messages say <strong>Person-at-Arms</strong> or <strong>People-at-Arms</strong> for the at-arms rank. Any other pairing, such as a Page to a noble, has to be recorded by an officer.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Kingdoms have different traditions. Yours may not allow every pairing above, for example an at-arms taking a Page. The ORK does not check this, so follow your kingdom&rsquo;s standards.</blockquote>' +
                '<h3>Adding a Peer or an Associate</h3>' +
                '<ol>' +
                '<li>Click <strong>Add a peer</strong> or <strong>Add an associate</strong>. Anyone can add a peer. <strong>Add an associate</strong> appears only if you hold one of the awards in the table above.</li>' +
                '<li>Check <strong>Who are they to you?</strong> at the top of the window, and change it if it is the wrong way round.</li>' +
                '<li>In <strong>Person</strong>, type at least two letters of their persona or username and pick them from the list. It searches every kingdom.</li>' +
                '<li>Choose a <strong>Title</strong>. The list comes from the associate&rsquo;s home kingdom. A title that is grayed out says why it is not available.</li>' +
                '<li>Set the <strong>Start date</strong>, and add a <strong>Note</strong> if you like (up to 400 characters). The other person sees the note.</li>' +
                '<li>Click <strong>Send request</strong>.</li>' +
                '</ol>' +
                '<p>The request sits on your card as <strong>Awaiting their confirmation</strong>. Nothing shows on either profile until they confirm.</p>' +
                '<h3>Writing In Your Own Title</h3>' +
                '<p>If your title is not in the list, choose <strong>Not listed? Write in your own title</strong>. Type it in <strong>Your title</strong> (for example Valkyrie-at-Arms, 3 to 60 characters), then pick the rank it is equal to under <strong>Counts as</strong>. Your own title is what shows, and reports treat it as that rank. The choice is missing if the associate&rsquo;s kingdom does not offer custom titles.</p>' +
                '<h3>Answering a Request</h3>' +
                '<p>When someone names you, a <strong>red dot</strong> appears on your avatar at the top of every page, with a number beside <strong>View Profile</strong> in the menu under it. The dot also counts other unread notifications. On My Amtgard you can answer in the <strong>Notifications</strong> card or under <strong>Waiting for you</strong> on the My Beltline card:</p>' +
                '<ul>' +
                '<li><strong>Confirm</strong> &mdash; the title is recorded right away and the sender is told.</li>' +
                '<li><strong>Decline</strong> &mdash; nothing is recorded and the sender is told. They cannot ask you for the same title again for 30 days.</li>' +
                '</ul>' +
                '<p>Dismissing the notification does not answer the request. It stays under <strong>Waiting for you</strong>, and the dot stays, until you answer or it runs out.</p>' +
                '<h3>Withdrawing, and Requests That Run Out</h3>' +
                '<p>Click <strong>Withdraw</strong> beside a request you sent to take it back. A request nobody answers expires after <strong>60 days</strong>; the sender gets a notice and can send it again. You can have 10 requests waiting at once and send 10 in a day.</p>' +
                '<h3>Where It Shows Once Confirmed</h3>' +
                '<ul>' +
                '<li>The <strong>Titles</strong> tab of the associate&rsquo;s profile, with the person who took them as <strong>Given By</strong>.</li>' +
                '<li>The About tab of both profiles, unless that player turned off <strong>Show My Beltline</strong> in <a href="#help/design-my-profile" class="orkdoc-xref" data-doc="design-my-profile">Design My Profile</a>.</li>' +
                '<li>The Knight or Paragon <a href="#help/beltline-explorers" class="orkdoc-xref" data-doc="beltline-explorers">Beltline Explorers</a>.</li>' +
                '</ul>' +
                '<h3>Ending an Association</h3>' +
                '<p>Either person can end it, and the other does not have to agree. Click <strong>Relinquish</strong> beside a peer or <strong>Release</strong> beside an associate, then confirm in the window. This also works for associations an officer recorded.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Ending an association takes effect at once and you cannot undo it yourself. It leaves both profiles and the Beltline Explorer, and the other person is told. It is kept as a revocation with your name and the date, which officers can see under <strong>Revoked Titles</strong> on the associate&rsquo;s profile. An officer of the associate&rsquo;s park or kingdom can restore it.</blockquote>' +
                '<h3>If It Will Not Let You</h3>' +
                '<ul>' +
                '<li><strong>No such award is on record</strong> &mdash; the person doing the taking does not have the award they need in the ORK. Ask an officer to add the missing award, or to record the association for you.</li>' +
                '<li><strong>They can&rsquo;t confirm requests in the ORK</strong> &mdash; the person is suspended, banned or a Legend. An officer can record it instead.</li>' +
                '<li><strong>They already asked you to confirm this</strong> &mdash; click <strong>Confirm theirs</strong> in the message.</li>' +
                '</ul>'
            },
            {
              id: 'court-planner',
              officer: true,
              audience: 'officer',
              since: '3.5.6',
              related: ['smart-court', 'recommendations-manager', 'officer-scroll-printing', 'giving-awards'],
              title: 'Court Planner',
              body: '<h2>Court Planner</h2>' +
                '<p>The <strong>Court Planner</strong> lets Monarchs, Regents, Prime Ministers and kingdom or park editors plan a court before it is held, run it live or from paper, and then write every grant to players\' records in one step. A court moves through three stages: <strong>Draft</strong>, <strong>Published</strong> and <strong>Complete</strong>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Words used on this page:</strong> a <strong>walk-on line</strong> is an award or title added for someone who was not on the plan, typed in while the court is Published (they go at the end of the order). <strong>Monarchy Only</strong> is a flag on a recommendation meaning its reason is for the Crown\'s eyes and is never printed or published. <strong>Court Cards</strong> are small printed cards, one per line, for the herald. <strong>Return to Planning</strong> sends a Published court back to Draft so you can reorder it. Other terms are in the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>.</blockquote>' +
                '<h3>Planning a Court</h3>' +
                '<ol>' +
                '<li>On your kingdom or park page, open the <strong>Admin Tasks</strong> tab and expand the <strong>Court Planner</strong> section. It lists the courts already planned.</li>' +
                '<li>Click <strong>Plan a Court</strong>, give the court a name and date, and choose how it will be run. This is a starting choice: <strong>Run at Court</strong> is preselected, and you are asked again, and the answer you give then is the one that counts, when you click <strong>Publish</strong>. See <em>Run at Court or Lock as Plan?</em> below.</li>' +
                '<li>Open the court to start building its list.</li>' +
                '</ol>' +
                '<h3>Two Choices That Sound Alike</h3>' +
                '<p>Two settings on a court are easy to mix up. They answer different questions:</p>' +
                '<table>' +
                '<thead><tr><th>Setting</th><th>Question it answers</th><th>Options</th></tr></thead>' +
                '<tbody>' +
                '<tr><td><strong>Court Type</strong> (Edit Details)</td><td>Who gives these awards?</td><td><strong>Local Court</strong>: the park gives them. <strong>Kingdom Court</strong>: the court is held at a park or event but the kingdom gives the awards, and it appears on the kingdom&rsquo;s court list. Only kingdom officers can change the type or record a Kingdom Court&rsquo;s grants.</td></tr>' +
                '<tr><td><strong>How it is run</strong> (suggested when you plan, confirmed when you Publish)</td><td>Will you record live, or afterwards?</td><td><strong>Run at Court</strong>: tap Grant or Skip as the herald calls each award. <strong>Lock as Plan</strong>: print the order now and record everything afterwards in one bulk action.</td></tr>' +
                '</tbody></table>' +
                '<h3>Your First Court</h3>' +
                '<ol>' +
                '<li>Keep the Court Type at what it already says. A park court is a Local Court; a court planned from the kingdom page is a Kingdom Court.</li>' +
                '<li>Plan the court a few days ahead and add lines from <strong>Add from Recs</strong> so each award carries its recommendation&rsquo;s reason. Write a Public Comment for each line.</li>' +
                '<li>Print the court packet and check the order with your herald.</li>' +
                '<li>Publish. Choose <strong>Run at Court</strong> if your recorder has a phone or laptop at court; choose <strong>Lock as Plan</strong> if you will work from paper. You can switch later, so this is not a trap.</li>' +
                '<li>After court, finish recording, walk through the checklist under <em>Before You Press Complete Court</em>, and complete it.</li>' +
                '</ol>' +
                '<h3>Building the List</h3>' +
                '<ul>' +
                '<li><strong>Add from Recs</strong> &mdash; pull awards straight from pending recommendations. The recommendation\'s rank and reason come with it.</li>' +
                '<li><strong>+ Award</strong> and <strong>+ Title</strong> &mdash; add an award or title for anyone, recommended or not.</li>' +
                '<li><strong>+ Note</strong> &mdash; put non-award business on the order of court, such as announcements or an officer changeover. A note can name the people it is about.</li>' +
                '</ul>' +
                '<p>Use <strong>Sort this Court</strong> (below) to arrange the list, then fine-tune by dragging a row by its grip handle or using its up and down arrows.</p>' +
                '<h3>Sort this Court</h3>' +
                '<p>While the court is a Draft, click <strong>Sort this Court</strong> under <strong>Sort Order</strong> in the side column. Choose what to sort by first, then add more levels under <strong>Then sort by&hellip;</strong> Each later level only settles ties left by the ones above it. Click <strong>Sort</strong> to apply.</p>' +
                '<ul>' +
                '<li><strong>Persona Name</strong> and <strong>Park</strong> &mdash; alphabetical, A to Z or Z to A.</li>' +
                '<li><strong>Award Precedence</strong> &mdash; by type of award. Unless you change it, the order is Ladder, Paragon, Master, Noble, Knight. To set your own, click types to move them into <strong>Sorted Award Types</strong> in the order you want them called; any you leave follow after. <strong>Ladder Rank</strong> runs ladder awards from low to high (1 &rarr; 10) or high to low. Other and custom awards count as Ladder, and associate titles as Noble.</li>' +
                '<li><strong>Granting Officer</strong> &mdash; by who gives the award, built the same way with <strong>Sorted Grantors</strong>. Awards whose grantor is not an officer go last.</li>' +
                '</ul>' +
                '<p>Tick <strong>Group by Recipient</strong> to keep each person&rsquo;s awards together so they are called up once. With Award Precedence, a person is placed by the highest type they receive. Notes keep their place in the order, except that a note that would split a grouped person&rsquo;s awards moves to just after them.</p>' +
                '<p><em>Example:</em> to have each officer hand out their awards in turn, from small to large, sort by <strong>Granting Officer</strong>, then by <strong>Award Precedence</strong>.</p>' +
                '<h3>The Grantor</h3>' +
                '<p>The <strong>grantor</strong> is the person who gives an award. It shows as a small pill under the court&rsquo;s name and on every award: a crown marks a kingdom officer, a tree marks a park officer.</p>' +
                '<ul>' +
                '<li><strong>For the whole court</strong> &mdash; click the pill under the court&rsquo;s name. It starts as the Monarch of whoever is giving the awards: the park&rsquo;s for a Local Court, the kingdom&rsquo;s for a Kingdom Court. You can change it until the court is Complete.</li>' +
                '<li><strong>For one award</strong> &mdash; click the pill on that award. Choose <strong>Same as the court</strong> to go back. You can change it until the award is granted.</li>' +
                '</ul>' +
                '<p>Pick one of the listed officers, or search for anyone else under <strong>Other</strong>, such as a Knight who is taking a Squire. Then click <strong>Save</strong>. The list offers the court&rsquo;s own officers; a Kingdom Court held at a park lists both the kingdom&rsquo;s and the park&rsquo;s, and a Local Court also offers the kingdom Monarch and Regent.</p>' +
                '<p>The grantor is printed on the court documents and scrolls, is filled in when you press <strong>Grant</strong>, is used by <strong>Mark all remaining Given</strong>, and is recorded as the giver on the player&rsquo;s award.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Changing a court&rsquo;s <strong>Court Type</strong> puts its grantor back to the Monarch, so set the type first. A Legend can be the grantor only for a court whose date has already passed.</blockquote>' +
                '<h3>Row Details &amp; Court Notes</h3>' +
                '<p>Expand a row, or click <strong>Expand all</strong>, to fill in its details. Changes save themselves a few seconds after you stop typing.</p>' +
                '<ul>' +
                '<li><strong>Public Comment</strong> &mdash; the citation for the award. It is published on the public Court Report and carried onto a Scrollery scroll. You can start from the recommendation\'s wording, rewrite it, or clear it. Public text boxes are tinted green with a megaphone icon.</li>' +
                '<li><strong>Internal Notes</strong> &mdash; private notes for the monarchy, never published. Internal text boxes are tinted yellow with an eye-slash icon. After the court is complete, officers who could manage the court still see the note in the award\'s details on the player\'s profile, under <strong>Officer Only</strong>; the recipient never does.</li>' +
                '<li><strong>Pass to Local</strong> &mdash; hand the award down to the recipient\'s home park to grant at their court.</li>' +
                '<li><strong>Artisans</strong> &mdash; name who made the scroll and regalia so the herald can thank them and the Court Report can credit them.</li>' +
                '</ul>' +
                '<p>On a court held at a park, <strong>Edit Details</strong> sets the <strong>Court Type</strong>. A <strong>Kingdom Court</strong> stays at its park and event, but its awards are given by the kingdom and it appears on the kingdom\'s court list. Only kingdom officers can change it or record its grants &mdash; the host park\'s officers can still plan the court, but cannot grant or complete it.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Who can plan a court:</strong> kingdom or park editors, and the Monarch, Regent or Prime Minister of the kingdom (or of the park, for a park court). <strong>Yes, a park Monarch can use the Court Planner</strong> for their own park: it appears in the <strong>Admin Tasks</strong> tab of your park page and plans park (Local) courts. A park Monarch cannot plan courts for the kingdom or for another park, and only kingdom officers can change a court&rsquo;s type or record a Kingdom Court&rsquo;s grants. Other officers (Champion, GMR) will not see the planner.</blockquote>' +
                '<h3>Moving an Award to Another Court</h3>' +
                '<p>Planned an award for the wrong court, or the recipient cannot make it? Move the line instead of removing it and adding it again:</p>' +
                '<ol>' +
                '<li>Expand the award&rsquo;s row and click <strong>Move to Another Court</strong>.</li>' +
                '<li>Pick the <strong>Destination court</strong> and click <strong>Move</strong>.</li>' +
                '</ol>' +
                '<p>The award leaves this court and goes to the end of the other court&rsquo;s running order. It keeps its artisans, comments, notes, and scroll and regalia tracking. If you had picked an officer as its grantor and the other court is given by a different park or kingdom, it takes that court&rsquo;s grantor instead; check the pill after you move it. If you were just typing in the row, wait for its button to read <strong>Saved</strong> before you move it.</p>' +
                '<ul>' +
                '<li>Only a Planned or Announced award can move. Once a line is staged, given or skipped it stays with its court.</li>' +
                '<li>The list shows courts in the same kingdom that you can manage and that are not Complete. If there are none, the button does not appear.</li>' +
                '<li>The move is refused if the other court already has that award for that person, or already carries the same recommendation.</li>' +
                '</ul>' +
                '<h3>Scrolls &amp; Regalia</h3>' +
                '<p>Each row has two status chips, one for its scroll and one for its regalia. Click a chip to set its state. The <strong>Resource Planning</strong> tab lists every scroll and piece of regalia the court needs, with status bars and a place to assign who makes each one.</p>' +
                '<h3>Run at Court or Lock as Plan?</h3>' +
                '<p>You are asked twice, and the second answer wins. When you click <strong>Plan a Court</strong> (or <strong>Save to Court</strong> in <a href="#help/smart-court" class="orkdoc-xref" data-doc="smart-court">Smart Court</a>) the form asks <em>How will this court be handled?</em>, with Run at Court preselected. That is only your starting intention. A Draft court has not been run either way yet. When you click <strong>Publish</strong>, a <strong>Publish Court</strong> window asks <em>How will this court be run?</em> again, and the button you press there sets the mode. It does not remember your planning choice, so pick deliberately.</p>' +
                '<h3>Publishing &amp; Running Court</h3>' +
                '<p>When the list is final, click <strong>Publish</strong> and choose how the court will be run:</p>' +
                '<ul>' +
                '<li><strong>Run at Court</strong> &mdash; a live ceremony. Use <strong>Grant</strong> or <strong>Skip</strong> on each award as the herald calls it, from a phone if you like. Several officers can run court together and see each other\'s changes as they happen.</li>' +
                '<li><strong>Lock as Plan</strong> &mdash; print the order of court now, and record the grants afterwards.</li>' +
                '</ul>' +
                '<p>You can switch between the two at any time after publishing.</p>' +
                '<h3>Draft, Published and Complete</h3>' +
                '<table>' +
                '<thead><tr><th></th><th>Draft</th><th>Published</th><th>Complete</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>How it gets there</td><td>A new court starts here</td><td><strong>Publish</strong> (then pick Run at Court or Lock as Plan)</td><td><strong>Complete Court</strong></td></tr>' +
                '<tr><td>Who can see it</td><td>Only people who can manage the court</td><td>Only people who can manage the court</td><td>Everyone, on the public Court Report (under Reports on the kingdom and park pages)</td></tr>' +
                '<tr><td>Add, remove, reorder lines</td><td>Yes, all of it</td><td>Add walk-on lines (they go at the end); drag-and-drop reordering is switched off, so use Return to Planning to rearrange</td><td>No</td></tr>' +
                '<tr><td>Grant or Skip a line</td><td>No</td><td>Yes</td><td>No</td></tr>' +
                '<tr><td>Edit court name, date, type, recorder</td><td>Yes</td><td>Yes</td><td>No</td></tr>' +
                '<tr><td>Reversible?</td><td>Yes</td><td>Yes: <strong>Return to Planning</strong> sends it back to Draft</td><td><strong>No</strong></td></tr>' +
                '<tr><td>Written to players&rsquo; records?</td><td>No</td><td>No</td><td>Yes, all granted lines at once</td></tr>' +
                '</tbody></table>' +
                '<p>So <strong>Publish does not announce anything</strong>: no player sees a published court. What it does is lock in the running order for the day, ask you how court will be run, fill in the recorder if none is set, and <strong>freeze which officers are named as the givers</strong>, so a court typed up after Coronation still credits the Crown that actually held it.</p>' +
                '<h3>The Recorder</h3>' +
                '<p>Every court has a <strong>recorder</strong>: the officer who records what happened to each line (and presses <strong>Complete Court</strong> if you worked from paper). The first time a court is published the ORK fills it in for you: the kingdom Prime Minister on a kingdom court; on a park court, the park&rsquo;s Prime Minister, then its Monarch, then its Regent, then the kingdom Prime Minister. If none of those seats is filled, the person who pressed Publish becomes the recorder. Change it any time before completion under <strong>Edit Details</strong> &rarr; <strong>Recorder</strong>.</p>' +
                '<p>If a published court is left unrecorded, the recorder is sent a reminder notification (or, if there is none, the Monarch, Regent and Prime Minister of that kingdom or park). <strong>Being named recorder does not give anyone access.</strong> They still need to be able to manage the court: a seated Monarch, Regent or Prime Minister, or someone with Edit access at the kingdom or park (see <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a>). A Prime Minister you have seated already qualifies, so you do not need to add anything for the default.</p>' +
                '<h3>Printing the Court Packet</h3>' +
                '<p><strong>Print Court Docs</strong> prints, one at a time or all together:</p>' +
                '<ul>' +
                '<li><strong>Order of Court</strong> &mdash; the running order for the herald</li>' +
                '<li><strong>Court Record</strong> &mdash; a sheet for the recorder to mark during court</li>' +
                '<li><strong>Prep Sheet</strong> &mdash; for scribes and regalia makers</li>' +
                '<li><strong>Court Cards</strong> &mdash; one card per award or item of business, six to a page, cut apart so the herald holds a stack instead of sheets</li>' +
                '</ul>' +
                '<p>The court warns you if the plan has changed since the packet was printed.</p>' +
                '<h3>Printing Scrollery Scrolls from the Planner</h3>' +
                '<p>Set a line\'s scroll status to <strong>Scrollery Print</strong>, then click <strong>Print Scrollery scrolls</strong> to print all of those scrolls together in running order. The planner checks every line first, carries each line\'s Public Comment onto its scroll as the citation, and offers to mark the scrolls Complete afterwards. See <a href="#help/scrollery" class="orkdoc-xref" data-doc="scrollery">The Scrollery</a> for more.</p>' +
                '<h3>Record Court &amp; Complete Court</h3>' +
                '<p>After the court is held:</p>' +
                '<ol>' +
                '<li><strong>Record Court</strong> &mdash; if you worked from paper, open it and enter what happened to each line.</li>' +
                '<li><strong>Mark all remaining Given</strong> &mdash; optionally record every line still outstanding in one click, each under its own grantor.</li>' +
                '<li><strong>Complete Court</strong> &mdash; press it to write the grants to players\' records.</li>' +
                '</ol>' +
                '<p><strong>Nothing reaches a player\'s record until you press Complete Court.</strong> Completing writes the grants to the player registry, links any recommendations to the awards they produced, and publishes the court on the public <strong>Court Report</strong> under Reports on the kingdom and park pages. If nothing has been recorded yet, the Complete Court window says so and offers <strong>Record Court first</strong>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Completing is final. A complete court cannot be reopened, edited or re-recorded, and a grant written to the registry can only be corrected by revoking the award on the player\'s record. Resolve anything questionable first.</blockquote>' +
                '<h3>What Complete Court Does, Line by Line</h3>' +
                '<ul>' +
                '<li><strong>Granted lines</strong> become real awards on each player&rsquo;s record, dated the court date and credited to the line&rsquo;s grantor.</li>' +
                '<li><strong>The citation</strong> (the line&rsquo;s Public Comment, or if that is empty the recommendation&rsquo;s reason) becomes the award&rsquo;s <strong>Note</strong> on the player&rsquo;s profile, where others can read it. A <strong>Monarchy Only</strong> recommendation&rsquo;s reason is never used. Internal Notes are never published.</li>' +
                '<li><strong>Recommendations</strong> behind granted lines are cleaned up and linked to the award they produced.</li>' +
                '<li><strong>Skipped lines</strong> write nothing.</li>' +
                '<li><strong>Safety net:</strong> if a player&rsquo;s record already holds the same award at the same rank dated the same day as the court, that line is cancelled instead of creating a duplicate. A different date is allowed, because the same rank can genuinely be earned again.</li>' +
                '<li><strong>The court</strong> becomes Complete and appears on the public Court Report.</li>' +
                '</ul>' +
                '<h3>Before You Press Complete Court</h3>' +
                '<ol>' +
                '<li>Every line is either <strong>Given</strong> or <strong>Skipped</strong>: no one left on &ldquo;planned&rdquo;.</li>' +
                '<li>Each recipient, award and <strong>rank</strong> is right. Compare against the printed Court Record.</li>' +
                '<li>The grantor on each line is the person who actually conferred it.</li>' +
                '<li>Read each <strong>Public Comment</strong> as if it were printed on the profile, because it will be. Move anything private into Internal Notes.</li>' +
                '<li>The court date is correct: it becomes the date of every award.</li>' +
                '<li>Nothing is still waiting to be recorded: if you worked from paper, you have run <strong>Record Court</strong> and its lines match what happened.</li>' +
                '</ol>' +
                '<h3>If You Find a Mistake Afterwards</h3>' +
                '<p>You cannot reopen the court, but the awards it wrote are ordinary awards on the player&rsquo;s record, and you fix them there (see <a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>):</p>' +
                '<ul>' +
                '<li><strong>Wrong rank, date, giver or note</strong> &mdash; on the player&rsquo;s profile click the pencil (<strong>Edit award</strong>) on that row.</li>' +
                '<li><strong>Wrong award or wrong player</strong> &mdash; click the revoke button on the mistaken row, then enter the right award with <strong>Enter Awards</strong>. The revoked row stays on the profile, marked revoked, and can be reactivated.</li>' +
                '</ul>' +
                '<p>Example: you completed the court and then noticed Lord Aldric was given Order of the Rose 3 instead of 4. Open his profile, edit the award and change the rank to 4. If it should have been a different award entirely, revoke the line and add the correct one.</p>'
            },
            {
              id: 'smart-court',
              officer: true,
              audience: 'officer',
              since: '3.5.6',
              related: ['court-planner', 'recommendations-manager', 'award-recommendations'],
              title: 'Smart Court & the Ladder Award Grid',
              body: '<h2>Smart Court &amp; the Ladder Award Grid</h2>' +
                '<p>The <strong>Ladder Award Grid</strong> report shows every active player\'s rank in each ladder award at a glance. It is listed under Reports on kingdom and park pages, and includes <strong>Last Award</strong> and <strong>Last Sign-in</strong> columns (also in its CSV export). A <strong>New Players</strong> box lists players without ladder awards who have signed in at least twice in the past 90 days.</p>' +
                '<p>The grid includes your kingdom\'s own ladder awards as well as the standard orders. A principality\'s grid also includes the ladder awards of its parent kingdom, so a rank earned under either is shown on one ladder.</p>' +
                '<h3>Who Is Next on a Ladder?</h3>' +
                '<p>This is what the grid is for. Each row is a player and each column is a ladder award (grouped and colour-coded by Knighthood path); the number in a cell is that player&rsquo;s current rank, and <strong>M</strong> means Master. It is both a full matrix and filterable down to one award:</p>' +
                '<ol>' +
                '<li>Open the grid from <strong>Reports</strong> on the kingdom or park page.</li>' +
                '<li>Under <strong>Filter by award(s)</strong>, click the award you care about, such as Order of the Warrior (you can click several; <strong>Clear</strong> resets). The grid narrows to that award.</li>' +
                '<li>Click the award&rsquo;s column heading to sort players by their rank in it. The rank slider (<strong>Rank 1 &ndash; 10+</strong>) shows only a range, for example everyone at rank 3 to 5.</li>' +
                '<li>Read the <strong>Last Award</strong> column: players with older dates have waited longest. Players marked with an <strong>R</strong> have a recommendation for a higher rank.</li>' +
                '</ol>' +
                '<p>Other filters: <strong>Filter players</strong> searches by persona, <strong>Include Inactive</strong> adds players who are not active, <strong>Show recent players without awards?</strong> adds people who have signed in but have no ladder awards, and the <strong>Knights</strong> and <strong>Masters</strong> cards at the top filter to those groups. Players with no ladder awards are hidden by default. The grid itself is a read-only report; looking at it changes nothing.</p>' +
                '<h3>Opening Smart Court</h3>' +
                '<p>You do <strong>not</strong> need to turn anything on to read the grid. Smart Court is an optional mode on top of it, offered only to officers who can plan courts. Switch it on and the cells become clickable. Either click the <strong>Smart Court</strong> button on the Ladder Award Grid, or click <strong>Plan Court from Smart Grid</strong> in the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> section of the <strong>Admin Tasks</strong> tab.</p>' +
                '<h3>Building a Court on the Grid</h3>' +
                '<ul>' +
                '<li>Click a player\'s cell to step them up one rank in that ladder. A <strong>+</strong> count shows how many ranks you have added. Matching recommendations are carried onto the court automatically.</li>' +
                '<li>An <strong>R</strong> marker means the player has a recommendation above their current rank. A recommendation is linked to the planned award only when the ranks match exactly; if several match, the one with the most seconds is chosen, then the oldest.</li>' +
                '<li>A <strong>crown</strong> means the player already has a line for that ladder on another open court. Hover it to see which.</li>' +
                '<li>An <strong>hourglass</strong> beside a name marks someone who has signed in within 60 days but has gone more than 180 days without an award.</li>' +
                '</ul>' +
                '<h3>Ladder Limit Assist</h3>' +
                '<p>If your park or region cannot give awards above a certain rank, choose that limit in <strong>Ladder Limit Assist</strong>. Cells at or above the limit are grayed out and any award above it is flagged in red. It is a guide only and never blocks you. Suspended players are hidden while Smart Court is on.</p>' +
                '<h3>Saving to a Court</h3>' +
                '<ol>' +
                '<li><strong>Save to Court</strong> &mdash; click it once your ranks are marked on the grid.</li>' +
                '<li><strong>Start a new court</strong> (name, date, an optional linked event, and a starting choice of <strong>Run at Court</strong> or <strong>Lock as Plan</strong>, which you confirm again when you Publish) or <strong>Add to an existing court</strong> &mdash; choose one.</li>' +
                '<li>The court opens in the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> for ordering, notes and printing.</li>' +
                '</ol>' +
                '<h3>What Is Permanent and What Is Not</h3>' +
                '<ul>' +
                '<li><strong>Clicking a cell</strong> only marks a pick on your own screen. It is kept in your browser, so it survives a refresh on the same computer, but it is not sent to the ORK and nobody else sees it. <strong>Clear All</strong> (press twice to confirm) throws the picks away.</li>' +
                '<li><strong>Save to Court</strong> adds each pick as a line (with its matching recommendation, if any) on a Court Planner court that is still Draft or Published. A line already on that court is not added twice.</li>' +
                '<li><strong>Nothing reaches a player&rsquo;s record</strong> until you press <strong>Complete Court</strong> in the Court Planner. Until then you can remove or change any line. See <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>.</li>' +
                '</ul>' +
                '<h3>Awards Planned on Future Courts</h3>' +
                '<p>When you view another player\'s profile, an <strong>Awards Planned on Future Courts</strong> card lists any awards planned for them on courts you manage. It helps avoid planning the same award twice. Players never see this card on their own profile, so a planned award stays a surprise.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Smart Court is a fast way to catch players who are overdue for recognition. Turn it on before a coronation or midreign and sweep the grid for hourglasses and R markers.</blockquote>'
            },
            {
              id: 'recommendations-manager',
              officer: true,
              audience: 'officer',
              since: '3.5.6',
              related: ['award-recommendations', 'court-planner', 'giving-awards'],
              title: 'Recommendations Manager',
              body: '<h2>Recommendations Manager</h2>' +
                '<p>The <strong>Recommendations Manager</strong> lets officers work through a kingdom\'s or park\'s whole recommendation queue on one page. Click <strong>Manage Recs</strong> on the <strong>Recommendations</strong> tab of your kingdom or park page to open it.</p>' +
                '<h3>Finding Recommendations</h3>' +
                '<p>Matching recommendations for the same player and award are gathered into one row. Use the search box and filters to narrow the list:</p>' +
                '<ul>' +
                '<li><strong>Eligibility</strong> &mdash; <strong>Open Recs</strong> (the default: the recipient does not already hold the award at the recommended rank, or the rank cannot be judged), <strong>Below Rec&rsquo;d</strong> (ladder awards where the recipient is below the recommended rank), <strong>Non-Ladder</strong> (knighthoods, titles and other awards without ranks), <strong>At or Above Rec&rsquo;d</strong> (the recipient already holds that rank or higher, so these are usually ready to dismiss), <strong>All</strong> or <strong>Snoozed</strong>. Snoozed recommendations appear only under <strong>Snoozed</strong> or <strong>All</strong>.</li>' +
                '<li><strong>Court status</strong> &mdash; any court status, not on a court, on any court, or on a specific court</li>' +
                '<li><strong>Park</strong> (kingdom level only) and <strong>rank</strong> filters. The rank filter is the funnel icon in the <strong>Rank</strong> column heading (a <strong>Rank</strong> button on a narrow screen): pick a start and an end rank, with <strong>M</strong> standing for Master awards, and choose whether to include non-ladder awards.</li>' +
                '<li><strong>Passed to local</strong> &mdash; a checkbox for recommendations a kingdom has passed down to a park.</li>' +
                '<li><strong>Status</strong> &mdash; <strong>Open</strong> (the default), <strong>Granted</strong>, <strong>Dismissed</strong> or <strong>All closed</strong>. Closed recommendations are kept, not deleted. A <strong>Granted</strong> row has nothing left to act on.</li>' +
                '</ul>' +
                '<p>The <strong>Support</strong> column shows how many other players have seconded a recommendation (for example <strong>+3</strong>). Click it, or the small arrow beside the row, to see every recommender, each reason, and who seconded with their notes. Badges on a row flag things worth a second look: <em>already has</em> or <em>covered by master</em> (the recipient already holds the award), <em>passed to local</em>, <em>retired</em>, and <em>Legend</em>.</p>' +
                '<p>Rows load in batches of 500 as you scroll, and the footer shows how many are loaded out of the total. The checkbox in the table heading selects only the rows loaded so far, not everything that matches your filters. <strong>Export CSV</strong> downloads the whole filtered list, not just what has loaded. The CSV includes a Legend column, so you can see which recipients would be receiving a posthumous honor.</p>' +
                '<h3>Sorting</h3>' +
                '<p>Click a column heading to sort by it; click it again to flip between ascending and descending. The sortable columns are <strong>Recipient</strong>, <strong>Award</strong>, <strong>Rank</strong>, <strong>Recommended</strong> (the date) and <strong>Support</strong>. Park, Reason, Court and Actions cannot be sorted. The default order is <strong>Recommended</strong>, newest first. Clicking Recipient, Award, Rank or Support starts ascending; Recommended starts newest first. Sorting re-runs the search, so it applies to every matching row, not only the ones loaded so far.</p>' +
                '<h3>Which Filter Shows What Is Still Pending?</h3>' +
                '<p>&ldquo;Pending&rdquo; means a recommendation nobody has granted or dismissed yet. To see those for your park:</p>' +
                '<ol>' +
                '<li>Open your park page, go to the <strong>Recommendations</strong> tab and click <strong>Manage Recs</strong>.</li>' +
                '<li>Leave <strong>Eligibility</strong> on <strong>Open Recs</strong> and <strong>Status</strong> on <strong>Open</strong>. Those are the defaults, and together they are the pending list.</li>' +
                '</ol>' +
                '<p>The other Eligibility choices slice that same list:</p>' +
                '<ul>' +
                '<li><strong>Below Rec&rsquo;d</strong> &mdash; ladder awards (awards with numbered ranks) where the player is below the rank recommended, so there is something to give. Ladder recommendations with no rank recorded also land here, because the ORK cannot tell whether they are met.</li>' +
                '<li><strong>Non-Ladder</strong> &mdash; awards with no ranks, such as knighthoods and titles. The ORK cannot check these against what the player holds, so you judge them yourself.</li>' +
                '<li><strong>At or Above Rec&rsquo;d</strong> &mdash; the player already holds that rank or higher. Usually safe to dismiss.</li>' +
                '</ul>' +
                '<h3>Acting on a Recommendation</h3>' +
                '<p>From any row, or for several selected rows at once:</p>' +
                '<ul>' +
                '<li><strong>Grant</strong> &mdash; opens <strong>Grant Award</strong> pre-filled from the recommendation, including its rank. A recommendation closed by a grant is recorded as granted and linked to its award, so it cannot be granted twice.</li>' +
                '<li><strong>Add to Court</strong> &mdash; puts the award on a court in the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>.</li>' +
                '<li><strong>Pass down</strong> &mdash; (kingdom level) for an award higher than the park would normally give, this grants the recipient\'s park authority to award it at this level. The recommendation appears on the park\'s Recommendations tab under <strong>Delegated by the Kingdom</strong>, and the park\'s officers are notified. Passing down requires Create authority at the kingdom (see the note below), and you can click the same button again to take the pass back.</li>' +
                '<li><strong>Monarchy Only</strong> (the eye icon, or the bulk bar) &mdash; hides the recommendation from everyone except officers; <strong>Unhide</strong> makes it visible again. A kingdom-level hide is seen by kingdom officers only, and a park-level hide by park and kingdom officers. Hidden rows carry a badge in the manager.</li>' +
                '<li><strong>Snooze</strong> &mdash; <strong>Snooze to Next Monarchy</strong> sets the recommendation aside until the Monarch or Regent at this level changes. <strong>Unsnooze</strong> returns it to the active list early. Only officers who can manage recommendations see that a recommendation is snoozed; everyone else sees a plain row.</li>' +
                '<li><strong>Dismiss</strong> &mdash; for an award already given or one you have no plans to give. Dismissed recommendations are kept, and can be found and restored later.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Officers who have been given Edit authority (a Champion or Guildmaster of Reeves seat carries none by itself) can open the manager, but closing a recommendation &mdash; Grant, Dismiss or Restore &mdash; requires Create authority (Monarch, Regent or Prime Minister). For other officers those buttons are shown locked, with the reason in the tooltip. One exception: anyone who can open the manager may <strong>Dismiss</strong> a recommendation they filed themselves.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Dismiss does not undo a grant. If an award was granted by mistake, open the recipient\'s profile (the person icon on the row) and revoke or delete it there. Also remember a kingdom can keep recommendations private entirely; players then see only the recommendations they submitted themselves, so do not assume a player can see what you can.</blockquote>' +
                '<h3>Add to Court: What the Window Does</h3>' +
                '<p><strong>Add to Court</strong> opens a window with two choices. <strong>Existing court</strong> lists the courts in your scope (a kingdom officer also sees park courts), each with its date and status. <strong>Create new court</strong> takes a court name and an optional date and makes the court on the spot, so you do not need one beforehand. The recommendation is then added to that court as a planned award, and the row shows a court badge. Rows already on the chosen court are skipped. Finish the job in the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>.</p>' +
                '<h3>Which Actions Can You Undo?</h3>' +
                '<ul>' +
                '<li><strong>Dismiss</strong> &mdash; reversible. Set <strong>Status</strong> to <strong>Dismissed</strong> and use <strong>Restore</strong>.</li>' +
                '<li><strong>Snooze</strong> &mdash; reversible. <strong>Unsnooze</strong>, or wait for the Monarch or Regent to change.</li>' +
                '<li><strong>Monarchy Only</strong> &mdash; reversible with <strong>Unhide</strong>.</li>' +
                '<li><strong>Pass down</strong> &mdash; reversible. Click the same button again to take the pass back.</li>' +
                '<li><strong>Add to Court</strong> &mdash; reversible until the court is complete. Remove the line from the court in the Court Planner.</li>' +
                '<li><strong>Grant</strong> &mdash; not undone from here. It writes an award to the player&rsquo;s record; fix a mistake by revoking the award on their profile.</li>' +
                '</ul>' +
                '<h3>Pass Down: Both Sides</h3>' +
                '<p>Pass down marks the recommendation as passed to the local park and does not take it off your list. It stays in your Manager with a <strong>passed to local</strong> badge, and you can filter for it with <strong>Passed to local</strong>. On the park side, it appears on the park&rsquo;s <strong>Recommendations</strong> tab under <strong>Delegated by the Kingdom</strong>, and the park&rsquo;s officers are notified.</p>' +
                '<p><strong>Do you lose your own authority?</strong> No. Passing down only sets a flag on the recommendation; it removes nothing from you. You can still grant it from your Manager, and the park can grant it too, because the park is not required to hold any special authority first (its officers use their normal park authority). Whichever side grants it, the recommendation is then closed, so coordinate so it is not granted twice. Click <strong>Pass down</strong> again to take the pass back.</p>' +
                '<p><strong>Example.</strong> A Monarch passes down a recommendation for a high rank. In the kingdom Manager it stays in the list with a <strong>passed to local</strong> badge. The park&rsquo;s Regent is notified and finds it on the park&rsquo;s <strong>Recommendations</strong> tab under <strong>Delegated by the Kingdom</strong>, ready to award at court.</p>' +
                '<h3>Snooze to Next Monarchy: Backlog Recipe</h3>' +
                '<p>Snooze hides a recommendation from the active list until the Monarch or Regent at that level changes. It is set per level, so a kingdom-level snooze lifts at a new kingdom coronation. A snoozed recommendation shows only under <strong>Snoozed</strong> or <strong>All</strong>, and only officers who can manage recommendations see that it is snoozed. To snooze you need a Monarch or Regent recorded for that level; otherwise the ORK refuses, since the snooze could never lift.</p>' +
                '<p>To triage an inherited backlog:</p>' +
                '<ol>' +
                '<li>Filter <strong>At or Above Rec&rsquo;d</strong>, select the rows and <strong>Dismiss</strong> them.</li>' +
                '<li>Filter <strong>Below Rec&rsquo;d</strong> and <strong>Non-Ladder</strong>. <strong>Add to Court</strong> or <strong>Grant</strong> the ones you will honor.</li>' +
                '<li>Select the rest you do not want to look at this reign and <strong>Snooze</strong> them. They return when the Crown changes, or sooner with <strong>Unsnooze</strong>.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Before a court, filter to <strong>Open Recs</strong>, sort by <strong>Support</strong>, and use <strong>Add to Court</strong> on the strongest ones. Then flip <strong>Status</strong> to <strong>Granted</strong> afterward to confirm what was given. Clear stale items out with <strong>At or Above Rec&rsquo;d</strong> + <strong>Dismiss</strong>.</blockquote>'
            }
          ]
        },

        {
          id: 'scrolls',
          title: 'Scrolls',
          icon: 'fas fa-scroll',
          articles: [
            {
              id: 'scrollery',
              audience: 'player',
              since: '3.5.8',
              related: ['print-my-scrolls', 'officer-scroll-printing', 'scrollery-credits'],
              title: 'The Scrollery',
              body: '<h2>The Scrollery</h2>' +
                '<p>The <strong>Scrollery</strong> prints award scrolls (certificates) straight from the award record. The recipient, rank, date, giver and issuing park all come from the award itself, so nothing is typed twice. Open <strong>Scrollery: Digital Scroll Builder</strong> under <strong>Reports and Utilities</strong> on the ORK home page (you must be logged in).</p>' +
                '<h3>What the Scrollery Prints</h3>' +
                '<ul>' +
                '<li><strong>Ladder orders</strong> &mdash; Battle, Crown, Dragon, Flame, Garber, Griffin, Hydra, Jovius, Lion, Mask, Owl, Rose, Smith, Warrior, Zodiac and archery (printed under your kingdom\'s own name for it). Each order has its own design.</li>' +
                '<li>A kingdom\'s own <strong>Custom Award</strong> and <strong>Custom Title</strong>, which print on a composed scroll you design in the Scrollery.</li>' +
                '</ul>' +
                '<p>Nothing else prints. Knighthoods, masterhoods, paragons, associate titles and noble titles are deliberately left to a scribe, and officer positions are jobs rather than honors. An award with no Print button is one of those &mdash; not a fault.</p>' +
                '<h3>The Landing Page</h3>' +
                '<p>Every logged-in player sees <strong>Print My Scrolls</strong>. Officers who may issue scrolls also see <strong>Print a Scroll</strong> and <strong>Print Scrolls in Bulk</strong>; if you hold office in more than one kingdom or park, choose which one to <strong>Issue for</strong>, since the issuing body\'s name and heraldry print on the scroll. ORK Admins get a search box to open the Scrollery for any kingdom or park.</p>' +
                '<h3>Designing a Scroll</h3>' +
                '<p>The <strong>Print a Scroll</strong> page reads top to bottom like the certificate. Work down it in order:</p>' +
                '<ol>' +
                '<li><strong>Award</strong> &mdash; choose the recipient and the award being honored.</li>' +
                '<li><strong>Customize Design</strong> &mdash; heraldry (kingdom, park or recipient) and layout, recoloring the knot border or ribbon, plain paper instead of parchment for some designs, and for Custom Awards and Titles a composed scroll of backgrounds, borders and rank symbols.</li>' +
                '<li><strong>Wording</strong> &mdash; the lettering <strong>Hand</strong> (each order has a default, or pick another), the flavor text and the citation. Flavor text uses the recipient\'s pronouns, which officers can override.</li>' +
                '<li><strong>Signature Line</strong> &mdash; sign in a script hand, or upload a transparent PNG of a real signature. An uploaded signature stays in your browser and is never sent to the ORK.</li>' +
                '<li><strong>Print</strong> &mdash; opens a preview first; nothing reaches the printer until you choose Print there.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Scrolls print the recipient\'s <strong>current</strong> persona name. An award record keeps no persona of its own, so reprinting an old grant letters the name the player goes by today.</blockquote>'
            },
            {
              id: 'print-my-scrolls',
              audience: 'player',
              since: '3.5.8',
              related: ['scrollery', 'viewing-awards', 'officer-scroll-printing'],
              title: 'Print My Scrolls',
              body: '<h2>Print My Scrolls</h2>' +
                '<p>The <a href="#help/scrollery" class="orkdoc-xref" data-doc="scrollery">Scrollery</a> is the ORK&rsquo;s scroll printer: it draws a certificate for an award straight from the award record, so the recipient, rank, date, giver and issuing park already on the record are filled in for you. Printing your own scrolls is free. It uses no credits and costs nothing; the <a href="#help/scrollery-credits" class="orkdoc-xref" data-doc="scrollery-credits">Scrollery Credits</a> article thanks the people who created the artwork and is not about payment.</p>' +
                '<p>Three terms you will see below: the <strong>Hand</strong> is the lettering style (the handwriting-like font); the <strong>citation</strong> is the text of the reason the award was given, printed on the scroll; <strong>Reason lines</strong> are ruled lines printed behind the citation so you can handwrite it yourself.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A scroll you print is drawn fresh from the ORK record, so treat it as a reproduction for your own use. It may not match the paper you were handed in court, and it prints your current persona name rather than the one you had then.</blockquote>' +
                '<p>Any player can print scrolls for awards on their own record. Click <strong>Print My Scrolls</strong> on the Awards tab of your own profile, or open the Scrollery and choose <strong>My Scrolls</strong>.</p>' +
                '<h3>Printing</h3>' +
                '<ol>' +
                '<li>Choose a lettering <strong>Hand</strong> and whether to include <strong>Reason lines</strong> (ruled lines behind the citation). These carry onto every scroll you open from the list.</li>' +
                '<li>View or print a single scroll from its row, or tick several rows and click <strong>Print selected</strong>. Tick one row, then shift-click another, to select everything between them.</li>' +
                '<li>A preview opens in a new tab. Nothing is sent to your printer by itself; choose Print there when you are ready. To keep a PDF instead, pick &ldquo;Save as PDF&rdquo; as the destination in your browser\'s print window.</li>' +
                '</ol>' +
                '<p>Large selections open in batches, one tab each, because browsers stop drawing full-page scrolls past a couple of dozen at a time.</p>' +
                '<h3>Filtering and Versions</h3>' +
                '<p>The list can be searched, sorted and paged. A <strong>Version</strong> column appears only when something in your list was drawn in more than one style: Battle in Arcane and Martial, and the Owl in Parchment, Cyanotype and Transparency. Pick the one you want before printing.</p>' +
                '<h3>When a Scroll Will Not Print</h3>' +
                '<ul>' +
                '<li><strong>Revoked awards</strong> cannot be printed by anyone, including you. They are left out of your list entirely rather than shown with a disabled button.</li>' +
                '<li>An award with <strong>no &ldquo;where given&rdquo; park or kingdom</strong> has no issuing body to letter on the scroll. This is common on older records. Ask an officer to set where it was given on the award record, and it will print.</li>' +
                '</ul>' +
                '<h3>Why Some Awards Don\'t Appear</h3>' +
                '<p>The list shows only the awards the Scrollery can draw: the ladder orders and your kingdom\'s Custom Awards and Custom Titles. Knighthoods, masterhoods, paragons, associate titles and noble titles are left to your kingdom\'s scribes on purpose, and offices are not printed at all. If one of those is missing, that is the reason &mdash; not a fault. Honors the Scrollery does not print can be requested from your park or kingdom officers or scribe. A scribe is the person who letters scrolls by hand. To find who to ask, open your park or kingdom page and look at the Officers card, which lists each officer by name.</p>' +
                '<p>A revoked award does not appear in the list at all. An award with no &ldquo;where given&rdquo; recorded does still appear; the list names the kingdom whose award list it was entered under. If such a row will not open, ask an officer to set where it was given.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your scroll prints your current persona name, even for an award you received years ago under a different name.</blockquote>'
            },
            {
              id: 'officer-scroll-printing',
              officer: true,
              audience: 'officer',
              since: '3.5.8',
              related: ['scrollery', 'court-planner', 'giving-awards'],
              title: 'Printing Scrolls as an Officer',
              body: '<h2>Printing Scrolls as an Officer</h2>' +
                '<p>Officers who may issue awards for a kingdom or park can print scrolls for the awards it grants &mdash; one at a time or a whole event at once.</p>' +
                '<h3>The Scrolls Card</h3>' +
                '<p>On your kingdom or park page, open the <strong>Admin Tasks</strong> tab. The <strong>Scrolls</strong> card has two links:</p>' +
                '<ul>' +
                '<li><strong>Print a Scroll</strong> &mdash; compose and print one scroll, choosing its design, wording and signature.</li>' +
                '<li><strong>Print Scrolls in Bulk</strong> &mdash; print every scroll for an event or a date range in one pass.</li>' +
                '</ul>' +
                '<h3>Printing While Granting</h3>' +
                '<p>After you grant a printable award in the <strong>Add Award</strong> window, a print button appears in the window\'s footer (&ldquo;Print the scroll for the award you just granted&rdquo;). On a player\'s Awards tab, award rows show a <strong>Print scroll</strong> button only where you are allowed to print, along with <strong>View scroll</strong> and <strong>Customize this scroll</strong>, which opens the composer filled in from that award.</p>' +
                '<h3>Printing in Bulk</h3>' +
                '<ol>' +
                '<li>Under <strong>Find awards</strong>, pick an <strong>Event</strong>, a <strong>From</strong> / <strong>To</strong> date range, or both to narrow a large event. If an event is not in the list, use <strong>Can&rsquo;t find the event?</strong> to enter its id.</li>' +
                '<li>Choose the lettering <strong>Hand</strong> and whether to include <strong>Reason lines</strong>, then click <strong>Find awards</strong>.</li>' +
                '<li>Tick the scrolls you want (or select all on the page) and click <strong>Print selected</strong>.</li>' +
                '</ol>' +
                '<h3>Before Court and After Court</h3>' +
                '<ul>' +
                '<li><strong>Before court</strong> &mdash; print from the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>: set each line to <strong>Scrollery Print</strong> and use <strong>Print Scrollery scrolls</strong>. Bulk printing cannot help yet, because it lists only awards already written to player records.</li>' +
                '<li><strong>After court</strong> &mdash; awards reach player records when you press <strong>Complete Court</strong>. From then on, use <strong>Print Scrolls in Bulk</strong>, pick the event, and print whatever is left.</li>' +
                '</ul>' +
                '<h3>Which Staff Can Print?</h3>' +
                '<p>Printing follows <strong>Edit authority</strong> over the park or kingdom, not job titles. Create authority (Monarch, Regent, Prime Minister) includes it, so a Prime Minister or Regent can print. Anyone else who has been given Edit authority by hand can print too. A Champion or Guildmaster of Reeves (GMR) seat carries no authority by itself, so they can print only if someone has granted them Edit authority under Roles &amp; Permissions. A person who only holds Edit authority can print but cannot grant awards. Authority is shown and managed under <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>; a Monarch who wants someone else to print should ask there how to give them Edit authority. If the Scrolls card does not appear for you, you do not hold it.</p>' +
                '<h3>Awards the Scrollery Cannot Print</h3>' +
                '<p>The Scrollery prints the ladder orders and Custom Awards or Custom Titles. Knighthoods, masterhoods, paragons, associate titles, noble titles and offices are left to a scribe (whoever letters scrolls by hand in your kingdom; a local job, not an ORK role, and defined in the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>) on purpose; see <a href="#help/scrollery" class="orkdoc-xref" data-doc="scrollery">The Scrollery</a> for the full list. For those, make the scroll by hand or have your kingdom&rsquo;s scribe produce it.</p>' +
                '<p><strong>Who is the scribe?</strong> &ldquo;Scribe&rdquo; is an ordinary word for whoever letters scrolls by hand in your kingdom, often an artisan or a Minister of Arts and Sciences. It is a local job, not an ORK role: being the scribe gives a person no access in the ORK, and there is no scribe seat to appoint. If you want a record of who made a scroll, keep that note yourselves. Other terms are in the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>.</p>' +
                '<h3>Who May Print a Scroll</h3>' +
                '<p>For any single award, a scroll may be printed by the <strong>recipient</strong>, by an officer with <strong>Edit authority</strong> over the park or kingdom the award was <em>given at</em> (not the recipient\'s home park), and by an ORK administrator. Being a player\'s home-park officer is not enough, and a revoked award cannot be printed by anyone. An award with no &ldquo;where given&rdquo; recorded cannot be printed by an officer until someone sets it on the award record.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Printing from the Court Planner uses the same Edit-authority rule for the court\'s issuing body (the kingdom for a Kingdom Court, even one held at a park). Being a court officer lets you plan a court but not necessarily print it.</blockquote>' +
                '<p>Only awards granted by your kingdom or park are listed &mdash; at a shared event, another group\'s awards are not included. A single print run is limited to <strong>200 scrolls</strong>; larger results come a page at a time with a link to the next. Runs open in batches of 25, one tab each, with a link per batch in case your browser blocks a pop-up.</p>' +
                '<h3>Scrolls from the Court Planner</h3>' +
                '<p>In the Court Planner, set a line\'s scroll status to <strong>Scrollery Print</strong> and use <strong>Print Scrollery scrolls</strong> to print the whole court in running order, with each line\'s citation. See <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>.</p>'
            },
            {
              id: 'scrollery-credits',
              audience: 'player',
              since: '3.5.8',
              related: ['scrollery', 'print-my-scrolls'],
              title: 'Scrollery Credits',
              body: '<h2>Scrollery Credits</h2>' +
                '<p>The Scrollery began as the <strong>Arcanyst Scroll Generator</strong>, originally created, along with its initial artwork, by <strong>Valory Fox</strong> (aka Ash). Its flavor text is credited in Arcanyst to <strong>Kisa</strong> (Shelly Alexandra).</p>' +
                '<p>Every certificate the ORK prints starts from that work. Thank you, Valory, and thank you to the Arcanyst.</p>'
            }
          ]
        },
        {
          id: 'events',
          title: 'Events',
          icon: 'fas fa-calendar-alt',
          articles: [
            {
              id: 'events-overview',
              title: 'Events Overview',
              audience: 'player',
              related: ['running-first-event', 'rsvp-attendance', 'event-schedule-board', 'gate-mode', 'kingdom-events', 'park-events-players'],
              body:'<h2>Events Overview</h2>' +
                '<p>Events are organized gatherings in Amtgard, ranging from local park activities to large kingdom-wide campouts and wars. The ORK serves as the central calendar and record for all events.</p>' +
                '<h3>Event Types</h3>' +
                '<p>Events are organized by the level of group hosting them:</p>' +
                '<ul>' +
                '<li><strong>Kingdom Events</strong> &mdash; Large-scale events hosted by a kingdom, such as coronation events, midreigns, wars, and inter-kingdom gatherings.</li>' +
                '<li><strong>Park Events</strong> &mdash; Events organized by a specific park, such as local tournaments, feasts, or special game days.</li>' +
                '<li><strong>Unit Events</strong> &mdash; Events hosted by fighting companies, households, or other player units.</li>' +
                '</ul>' +
                '<p>Running an event for the first time? Start with <a href="#help/running-first-event" class="orkdoc-xref" data-doc="running-first-event">Running Your First Event: Start to Finish</a>.</p>' +
                '<h3>Event Details</h3>' +
                '<p>Each event in the ORK includes:</p>' +
                '<ul>' +
                '<li><strong>Name</strong> &mdash; the event title</li>' +
                '<li><strong>Description</strong> &mdash; details about the event (may include formatted text)</li>' +
                '<li><strong>Start and End Dates</strong> &mdash; when the event takes place (with times)</li>' +
                '<li><strong>Event Type</strong> &mdash; an optional type such as Coronation, Midreign, Day Event, Park Raid, Meeting, or Althing</li>' +
                '<li><strong>Admission &amp; Fees</strong> &mdash; one or more admission tiers and their prices (a tier with no charge shows as "Free"), plus an optional ticket button</li>' +
                '<li><strong>Location</strong> &mdash; street address, city, province, and postal code, with a map</li>' +
                '<li><strong>Links</strong> &mdash; optional external links such as registration, rules, or a Discord server</li>' +
                '<li><strong>Heraldry and banner</strong> &mdash; an optional event logo and a custom hero banner</li>' +
                '<li><strong>Weather</strong> &mdash; a forecast for the venue as the event gets close</li>' +
                '</ul>' +
                '<h3>The Event Page Tabs</h3>' +
                '<p>Every event page is a planning workspace organized into tabs:</p>' +
                '<ul>' +
                '<li><strong>Details</strong> &mdash; the description, the <strong>Admission &amp; Fees</strong> card (with a ticket button such as <strong>Buy Tickets</strong> when the organizers have added one), and any <strong>Links</strong></li>' +
                '<li><strong>Schedule</strong> &mdash; everything happening at the event, shown as a <strong>Board</strong> or a <strong>List</strong> (see <a href="#help/event-schedule-board" class="orkdoc-xref" data-doc="event-schedule-board">The Event Schedule Board</a>)</li>' +
                '<li><strong>Feast</strong> &mdash; meals with their menus, costs, dietary notes, and allergens</li>' +
                '<li><strong>Attendance</strong> &mdash; who has signed in to the event</li>' +
                '<li><strong>RSVPs</strong> &mdash; how many players are Going or Interested</li>' +
                '<li><strong>Staff</strong> &mdash; the people running the event and their roles</li>' +
                '<li><strong>Map</strong> &mdash; an embedded map of the venue with an <strong>Open in Maps</strong> button (when the event has a location)</li>' +
                '<li><strong>Admin Tasks</strong> &mdash; only visible to people who can manage the event: permissions, cancelling or postponing, and a history of changes</li>' +
                '</ul>' +
                '<h3>Cancelled and Postponed Events</h3>' +
                '<p>An event that has been called off stays on the ORK, so that anyone following an old link sees what happened. A banner on its page says <strong>Cancelled</strong> or <strong>Postponed</strong>, with a note from the organizers if they left one, and the same label appears beside it in event lists and calendars. You cannot RSVP to a cancelled event, but you can remove an RSVP you already made. A postponed event still takes RSVPs. Organizers: see <a href="#help/creating-events" class="orkdoc-xref" data-doc="creating-events">Creating Events</a> for how to do this.</p>' +
                '<h3>Finding Events</h3>' +
                '<p>You can find events listed on kingdom and park profile pages under the <strong>Events</strong> tab, as a list, a calendar, or a map. Clicking an event on the calendar opens a quick-look popup with its dates, host park, description, and RSVP buttons; click <strong>See Full Details</strong> to open the full event page. On the kingdom Events tab, a crown icon shows when the Kingdom Monarch or Regent has RSVP\'d to an event.</p>' +
                '<h3>Showing a Schedule on Another Website</h3>' +
                '<p>A published event&rsquo;s schedule can be shown on a kingdom or park website. A small embed widget reads the event&rsquo;s public schedule and links back to the full event page. It says so if the event is cancelled or postponed. Drafts never appear. The web steward adds a <code>div</code> with class <code>ork-schedule</code> and a <code>data-event</code> number (the event id), optionally a <code>data-detail</code> number for one specific date, and loads the ORK&rsquo;s <code>ork-schedule.js</code> script. Without a date it shows the next upcoming one. Ask your web steward; the ORK has no button that writes this code for you.</p>' +
                '<h3>Sharing an Event</h3>' +
                '<p>On an event\'s detail page, click the <strong>Share</strong> button to copy a direct link to the event to your clipboard. You can then paste it into a message, email, or social media post so others can find the event quickly.</p>' +
                '<p>Kingdom officers can also show another kingdom&rsquo;s event on their own kingdom&rsquo;s Events tab with <strong>Share with My Kingdom</strong>. See <a href="#help/kingdom-events" class="orkdoc-xref" data-doc="kingdom-events">Kingdom Events &amp; Calendar</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Check your kingdom\'s event listings regularly to stay up to date on upcoming gatherings in your area.</blockquote>'
            },
            {
              id: 'creating-events',
              officer: true,
              title: 'Creating Events',
              audience: 'officer',
              related: ['running-first-event', 'event-planning', 'event-schedule-board', 'event-signin-links', 'event-payments', 'kingdom-events'],
              body: '<h2>Creating Events</h2>' +
                '<p>Officers with event management authority can create new events in the ORK. This is typically available to kingdom and park officers. New to this? <a href="#help/running-first-event" class="orkdoc-xref" data-doc="running-first-event">Running Your First Event: Start to Finish</a> lists every step in order.</p>' +
                '<h3>I Am an Autocrat, Not an Officer</h3>' +
                '<p>You do not need to be an officer to run an event, but the creating step needs officer authority over the park or kingdom. Ask your park or kingdom officer (Monarch, Prime Minister, or whoever manages events) to create the event, then to add you on the <strong>Staff</strong> tab with your role (for example Autocrat) and the powers <strong>Can manage event details</strong>, <strong>Can manage attendance</strong>, <strong>Can manage schedule</strong>, and <strong>Can manage feast</strong> ticked. From then on you can edit and run the event yourself.</p>' +
                '<h3>Park Event or Kingdom Event?</h3>' +
                '<ul>' +
                '<li><strong>Park event</strong> &mdash; created from a park&rsquo;s Events tab. Right for local days, tournaments, and feasts. It shows on that park&rsquo;s page and also in the kingdom&rsquo;s Events tab, where it can be filtered as a park event.</li>' +
                '<li><strong>Kingdom event</strong> &mdash; created from the kingdom&rsquo;s Events tab. Right for coronations, midreigns, and wars. Leave <strong>Host Park</strong> blank.</li>' +
                '<li><strong>Host Park</strong> (kingdom Add Event window) &mdash; optional. Pick a park when a specific park is hosting the event; if the event has no address of its own, the park&rsquo;s address is used for the location.</li>' +
                '</ul>' +
                '<h3>Creating a New Event</h3>' +
                '<ol>' +
                '<li><strong>Add Event</strong> &mdash; click it on a kingdom or park\'s Events tab.</li>' +
                '<li>Choose what you are adding: <strong>Amtgard Event</strong> (a full event with its own page, RSVPs, sign-ins, schedule, staff, and feast) or <strong>Calendar Item</strong> (a lightweight calendar entry; see <a href="#help/kingdom-events" class="orkdoc-xref" data-doc="kingdom-events">Kingdom Events &amp; Calendar</a>).</li>' +
                '<li>Enter the <strong>Name</strong> and dates. From a kingdom, optionally pick a <strong>Host Park</strong>; leave it blank for a kingdom-level event.</li>' +
                '<li>Click <strong>Create Event</strong> to make it visible to members right away, or <strong>Save as Draft</strong> to keep it hidden while you build it.</li>' +
                '<li>On the new event page, click <strong>Edit Details</strong> and fill in the description, fees, location, and links (see below). If it is still a draft, click <strong>Publish</strong> when it is ready: members cannot see it or RSVP until you do.</li>' +
                '</ol>' +
                '<h3>Copy From a Past Event</h3>' +
                '<p>Running the same event again?</p>' +
                '<ol>' +
                '<li><strong>Copy from past event</strong> &mdash; open it and pick the source event.</li>' +
                '<li>Tick what to bring along: <strong>Event Details</strong> (description, address, fees, links), <strong>Schedule</strong>, <strong>Staff</strong>, <strong>Feast</strong>, and <strong>Banner</strong>. Use <strong>Select all</strong> to take everything.</li>' +
                '</ol>' +
                '<p>Banned or deactivated staff are skipped.</p>' +
                '<h3>Filling In the Details</h3>' +
                '<p>On the event page, click <strong>Edit Details</strong> to open the <strong>Edit Event Details</strong> window. It is organized into sections:</p>' +
                '<ul>' +
                '<li><strong>Event Name &amp; Type</strong> &mdash; the name and an optional <strong>Event Type</strong> (Coronation, Midreign, Endreign, Crown Qualifications, Day Event, Park Raid, Meeting, Althing, Interkingdom Event, Weaponmaster, Warmaster, Dragonmaster, or Other). There is no campout type, and the type is optional: pick the closest fit (a Midreign or Coronation campout keeps its own type, a park camping trip is usually Other) or leave it blank.</li>' +
                '<li><strong>Dates</strong> &mdash; the start and end date and time. An event cannot end before it starts. If the event has a schedule, changing the dates moves it too (see <strong>Changing the Dates</strong> below).</li>' +
                '<li><strong>Admission &amp; Fees</strong> &mdash; click <strong>Add Fee</strong> once for each admission tier (for example, adult, child, or feast-included) and give each one a price. You can also add a ticket link with a <strong>Label</strong> (default <strong>Buy Tickets</strong>) and a <strong>URL</strong> for online ticketing or payments; it appears as a button inside the Fees card. The ORK does not take payment: the ticket button is a link out to wherever you collect money. The tiers you add here are also the ticket types your staff choose from when they record who has paid (see <a href="#help/event-payments" class="orkdoc-xref" data-doc="event-payments">Event Payments &amp; Paid Tickets</a>). For pre-paid feast, add a feast tier (or a ticket link) and say how to pay in the description.</li>' +
                '<li><strong>Description</strong> &mdash; details about the event. Click <strong>Help Me Write&hellip;</strong> for a starter outline instead of a blank box. It only drops a template outline into the box on your own screen, and sends nothing anywhere; if you have already typed text, it asks before replacing it, and you can click it again for a different outline.</li>' +
                '<li><strong>External Links</strong> &mdash; click <strong>Add Link</strong> for registration pages, rules, a Discord server, and so on.</li>' +
                '<li><strong>Location</strong> and <strong>Map Link</strong> &mdash; the venue address, which drives the map and the weather forecast. The ORK looks up the address you type, so for a rural campsite with no street address enter the nearest street address or town, then paste a link to the exact spot in <strong>Map URL</strong> (a Google Maps link works) so people can find the gate. The forecast follows the location you enter, so a nearby town gives nearby weather. If the address cannot be found, the map and forecast may not appear. On a park-hosted event, leaving the address blank uses the park&rsquo;s address.</li>' +
                '</ul>' +
                '<h3>Draft Events</h3>' +
                '<p>An event in <strong>Draft</strong> is hidden from members and carries a DRAFT pill in the Events list. Only its creator, people authorized to edit the event, and event staff with at least one power can open it; anyone else is told that the event is not visible. To start hidden, click <strong>Save as Draft</strong> instead of <strong>Create Event</strong> in the Add Event window. On the event page, <strong>Hide as draft</strong> pulls a published event back, and <strong>Publish</strong> makes it visible again. Drafts are also kept out of the public schedule embed.</p>' +
                '<h3>Events, Dates, and Occurrences</h3>' +
                '<p>One event can have several dates, called <strong>occurrences</strong> &mdash; for example a yearly Coronation or a monthly feast. Each occurrence has its own dates, location, fees, RSVPs, schedule, staff, and attendance. From the event&rsquo;s overview page (the one marked <strong>Event Template</strong>), managers click <strong>Add Occurrence</strong> to create the next date, then fill in its details on the next page. Renaming an event renames every occurrence, and you are warned first. In <strong>Edit Event Details</strong>, <strong>Delete Occurrence</strong> is only available while the occurrence has no attendance or RSVPs; otherwise the button is greyed out. An occurrence with recorded payments cannot be deleted either. Cancel it instead, as described below.</p>' +
                '<h3>Changing the Dates</h3>' +
                '<p>When you change an event&rsquo;s dates in <strong>Edit Details</strong>, its schedule items move with it. A notice in the window tells you before you save.</p>' +
                '<ul>' +
                '<li>Each item keeps its time of day and its length.</li>' +
                '<li>It stays on the same day of the week when the new dates include one, so Saturday&rsquo;s items stay on Saturday. Otherwise it goes to the nearest day of the week that they do include.</li>' +
                '<li>Changing only the end date moves just the items on days that the event no longer covers.</li>' +
                '<li>Changing only the start or end time moves nothing.</li>' +
                '</ul>' +
                '<p>Look over the schedule afterwards, especially if the event is now shorter, because items from different days can end up on the same day.</p>' +
                '<h3>Cancelling or Postponing</h3>' +
                '<p>If an event will not go ahead as planned, cancel or postpone it so that people are told. You need to be able to manage the event&rsquo;s details.</p>' +
                '<ol>' +
                '<li>On the event page, open <strong>Admin Tasks</strong> and click <strong>Cancel or Postpone</strong>. (The same choice is in the <strong>Edit Event Details</strong> window, as <strong>Cancel or Postpone Event</strong>.)</li>' +
                '<li>Choose <strong>Cancelled</strong> (it is not happening, and no one can RSVP or sign in) or <strong>Postponed</strong> (it will happen later, and RSVPs stay open).</li>' +
                '<li>Add a <strong>Note</strong> if you like, for example why, or when to expect news. Everyone can see it.</li>' +
                '<li>Click <strong>Save</strong>.</li>' +
                '</ol>' +
                '<p>Everyone who RSVP&rsquo;d or holds a paid ticket gets a notification on their My Amtgard dashboard. The ORK does not email them, so also post the news wherever your players talk. Nobody is notified for a draft or an event that is already over, or when you only change the note. The RSVPs, schedule and payments are all kept, and only the date you are looking at is affected, not the event&rsquo;s other occurrences.</p>' +
                '<p><strong>Putting it back on:</strong> for a postponed event with a new date, first change the dates in <strong>Edit Details</strong>, then click <strong>Put back on</strong> in the banner. People who RSVP&rsquo;d or paid are told that it is back on, with the date shown at that moment, which is why the date comes first.</p>' +
                '<h3>After the Event</h3>' +
                '<p>Credits come from sign-ins, so there is nothing to submit or close. Do this the day after:</p>' +
                '<ol>' +
                '<li>Enter any sign-ins you missed on the <strong>Attendance</strong> tab (late sign-ins and staff included). They are credited to the event&rsquo;s dates (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>).</li>' +
                '<li>Fix a wrong class or credit amount with the edit button on that attendance row.</li>' +
                '<li>Click <strong>Attendance Report</strong> on the event page to review who was credited.</li>' +
                '<li>If you recorded payments, download the log from the <strong>Payments</strong> tab of <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a> for your treasurer.</li>' +
                '<li>Revoke any sign-in links you no longer want live (they also expire on their own 24 hours after the event ends).</li>' +
                '</ol>' +
                '<p>The full start-to-finish order is in <a href="#help/running-first-event" class="orkdoc-xref" data-doc="running-first-event">Running Your First Event: Start to Finish</a>.</p>' +
                '<h3>Planning the Rest</h3>' +
                '<p>Once the event exists, build out its schedule, staff, and feast from the event page tabs. See <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning: Schedule, Staff &amp; Feast</a>, <a href="#help/event-schedule-board" class="orkdoc-xref" data-doc="event-schedule-board">The Event Schedule Board</a>, and <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> You must be logged in with appropriate officer authority to create events. Event Staff with the manage capability can also edit an event\'s details. If you do not see the creation option, contact your kingdom or park officers.</blockquote>'
            },
            {
              id: 'rsvp-attendance',
              title: 'RSVP & Event Attendance',
              audience: 'player',
              related: ['events-overview', 'event-signin-links', 'gate-mode', 'event-payments', 'how-attendance-works', 'event-planning'],
              body:'<h2>RSVP & Event Attendance</h2>' +
                '<p>The ORK allows players to indicate their plans for upcoming events and tracks actual attendance for events that have occurred.</p>' +
                '<h3>RSVPing to Events</h3>' +
                '<p>When viewing an event with upcoming dates, logged-in players can RSVP to indicate their plans:</p>' +
                '<ul>' +
                '<li><strong>Going</strong> &mdash; You plan to attend the event.</li>' +
                '<li><strong>Interested</strong> &mdash; You are considering attending but have not committed.</li>' +
                '</ul>' +
                '<ol>' +
                '<li><strong>RSVP</strong> &mdash; click the button on the event\'s date entry.</li>' +
                '<li><strong>Going</strong> or <strong>Interested</strong> &mdash; pick the one that fits your plans.</li>' +
                '</ol>' +
                '<p>You can change or remove your RSVP at any time by clicking the button again &mdash; it toggles on and off. You can also RSVP straight from the Events list on a kingdom or park page, or from the quick-look popup that opens when you click an event on the calendar. A cancelled event takes no new RSVPs, but you can still remove yours.</p>' +
                '<h3>Your RSVPs</h3>' +
                '<p>Events you have RSVP\'d to are listed on your <strong>My Amtgard</strong> dashboard and in the <strong>Event RSVPs</strong> card on your profile. If one is cancelled or postponed, it is marked there and you get a notification. An event stays on that list until its last day is over, not just until it starts, so on the day you can use it to jump straight to the event you are standing at.</p>' +
                '<h3>If You Have Paid for an Event</h3>' +
                '<p>When the organizers record your payment, you see a <strong>PAID</strong> label and what you paid for on the event page, and a <strong>PAID</strong> label beside the event on your own profile. If you paid but have not RSVP&rsquo;d, you get a notification asking you to confirm, and a <strong>Join the RSVP list</strong> button. Nobody RSVPs for you, and until you join, only officers and event staff see that you are coming. Paid and see nothing? Ask the organizers; they record payments by hand.</p>' +
                '<h3>RSVP Counts</h3>' +
                '<p>Each event displays a count of how many players are Going or Interested. This helps the community gauge interest and helps event organizers plan accordingly.</p>' +
                '<h3>RSVP List (Event Managers)</h3>' +
                '<p>People who can manage the event\'s attendance see the full list on the <strong>RSVPs</strong> tab, with a <strong>Filter by name&hellip;</strong> box, CSV export, and print. Each row shows the player, their <strong>Kingdom</strong> and <strong>Park</strong>, their <strong>Status</strong> (Going or Interested), a <strong>Waivered?</strong> column showing whether their profile is marked as having a waiver, and a <strong>Paid for</strong> column where you record payments (see <a href="#help/event-payments" class="orkdoc-xref" data-doc="event-payments">Event Payments &amp; Paid Tickets</a>). A <strong>BANNED</strong> label marks anyone who is banned or currently suspended: speak to the monarchy before the event. Follow your kingdom, park, or event policy for confirming waivers at check-in.</p>' +
                '<p>The column is a hint, not a gate: the ORK does not stop anyone from signing in. At the gate, add &ldquo;check waivers&rdquo; to your checklist. A grey circle means no waiver is marked on the profile, so follow your local policy for getting one signed (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</p>' +
                '<h3>Getting RSVPs and Counting Feast</h3>' +
                '<p>RSVP is for the whole event only: <strong>Going</strong> or <strong>Interested</strong>, with no separate feast sign-up. To get people to RSVP, share the event link with the <strong>Share</strong> button and ask for a <strong>Going</strong> RSVP. For a feast headcount, count the <strong>Going</strong> RSVPs, then open the <strong>Feast</strong> tab&rsquo;s Dietary Summary to see what those people can eat (see <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning</a>). Going does not mean eating, so if you need a firm meal count, ask people to tell you in the event description&rsquo;s instructions (for example, a form or Discord post you link under <strong>External Links</strong>) or sell a feast ticket through your own ticketing link and record who has paid (see <a href="#help/event-payments" class="orkdoc-xref" data-doc="event-payments">Event Payments &amp; Paid Tickets</a>).</p>' +
                '<h3>Checking In From the RSVP List</h3>' +
                '<p>Once sign-ins are open, each RSVP row has quick check-in buttons:</p>' +
                '<ul>' +
                '<li><strong>Check-in as [class]</strong> &mdash; signs the player in as the class they last played, in one click</li>' +
                '<li><strong>Check-in as...</strong> &mdash; opens a window to pick a different class</li>' +
                '</ul>' +
                '<p>Set the <strong>Sign-in Credits</strong> box in the column header before you start; quick check-ins use that number. Checked-in players show <strong>Checked In</strong>. For a busy gate, or more than one person checking in, use <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a> instead.</p>' +
                '<h3>Recording Event Attendance</h3>' +
                '<p>Event attendance is separate from RSVPs. People with attendance authority for the event can record who actually attended and what class they played on the <strong>Attendance</strong> tab, using the <strong>Add Attendance</strong> form (Player, Class, Credits). Sign-ins open 24 hours before the event start time; until then the page shows when they can be processed. Each player can be signed in once per event date, whether by staff or by themselves, and nobody can be signed in to a cancelled event. Players can also sign themselves in with a QR code (see <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a>).</p>' +
                '<h3>Which Date a Sign-In Gets</h3>' +
                '<p>Every check-in on the event page &mdash; the Attendance tab form, both RSVP check-in buttons and Gate Mode &mdash; is dated by the same rule: <strong>today</strong> while the event is running, otherwise the <strong>event\'s first day</strong>. So if you catch up on sign-ins a week after a tournament, they are still credited to the event\'s dates, not to the day you entered them.</p>' +
                '<p>For past events, the RSVP buttons are hidden and replaced with a static attendance count showing how many players attended.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> RSVPing helps event organizers estimate turnout for food, supplies, and site fees. Even an "Interested" RSVP is helpful information.</blockquote>'
            },
            {
              id: 'event-planning',
              officer: true,
              title: 'Event Planning: Schedule, Staff & Feast',
              audience: 'officer',
              since: '3.5.3',
              related: ['event-schedule-board', 'creating-events', 'gate-mode', 'event-payments', 'event-signin-links', 'profile-sections'],
              body:'<h2>Event Planning: Schedule, Staff &amp; Feast</h2>' +
                '<p>Every event page doubles as a planning workspace. Organizers can build the schedule, appoint staff with exactly the powers they need, and plan the feast, all on the event itself.</p>' +
                '<h3>Building the Schedule</h3>' +
                '<p>On the <strong>Schedule</strong> tab, click <strong>Add Schedule Item</strong>. Each item has:</p>' +
                '<ul>' +
                '<li><strong>Title</strong>, <strong>Start Time</strong>, and <strong>End Time</strong> &mdash; items can run past midnight or across several days, and the end time shows its weekday when it lands on a different day</li>' +
                '<li><strong>Location</strong> &mdash; where on site it happens (for example, "North Field")</li>' +
                '<li><strong>Primary Category</strong> and an optional <strong>Secondary Category</strong> &mdash; Administrative, Tournament, Battlegame, Arts and Sciences, Class, Feast and Food, Court, Meeting, Roleplay and Quests, or Other. Categories color-code the schedule and let visitors filter it.</li>' +
                '<li><strong>Item Lead(s)</strong> &mdash; the people running the activity, linked to their profiles</li>' +
                '<li><strong>Description</strong> &mdash; any extra details</li>' +
                '</ul>' +
                '<p>The List view groups items by day with <strong>Start</strong>, <strong>End</strong>, <strong>Title</strong>, <strong>Location</strong>, <strong>Lead(s)</strong>, and <strong>Description</strong> columns. Use the pencil to edit an item or &times; to remove it. For faster entry, see <a href="#help/event-schedule-board" class="orkdoc-xref" data-doc="event-schedule-board">The Event Schedule Board</a>. If the event&rsquo;s dates change, the schedule moves with them (see <a href="#help/creating-events" class="orkdoc-xref" data-doc="creating-events">Creating Events</a>).</p>' +
                '<h3>Event Staff</h3>' +
                '<ol>' +
                '<li><strong>Add Staff</strong> &mdash; click it on the <strong>Staff</strong> tab.</li>' +
                '<li><strong>Role</strong> &mdash; enter the job, for example Autocrat or Gate Staff.</li>' +
                '<li><strong>Player</strong> &mdash; choose who holds it.</li>' +
                '<li>Tick the powers they should have:</li>' +
                '</ol>' +
                '<ul>' +
                '<li><strong>Can manage event details</strong> &mdash; edit the event\'s details, artwork, and settings, cancel or postpone it, and <strong>Publish</strong> or unpublish the event (no other power controls Publish). It also covers the other three powers. Staff of a date that is over can still edit that date, but publishing and the artwork belong to the staff of the current one.</li>' +
                '<li><strong>Can manage attendance</strong> &mdash; sign players in, use <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a> and the RSVP check-in buttons, record payments, register newcomers at the gate, remove RSVPs, and generate sign-in links</li>' +
                '<li><strong>Can manage schedule</strong> &mdash; add, edit, and remove schedule items</li>' +
                '<li><strong>Can manage feast</strong> &mdash; add, edit, and remove feast items and see the Dietary Summary</li>' +
                '</ul>' +
                '<p>Staff can be added while an event is still a draft, and staff with any of these powers can see the draft; members cannot until it is published.</p>' +
                '<p>The powers stack, so you can appoint a feastcrat or gatecrat without making them a park officer. Someone can run the schedule and the feast but not touch attendance, exactly as you set it. A staff member who can manage the feast but not the schedule can change feast items only; other schedule items stay read-only for them.</p>' +
                '<p><strong>Roles with no boxes ticked:</strong> a role does not need any power. Leave all four unticked and the person is simply listed on the Staff tab as a display-only role, with no extra access. That is the right choice for people such as reeves, marshals, a Troll gate crew, or a head cook, whose job happens on the field rather than in the ORK. The four powers cover only what the ORK lets someone edit, so there is no &ldquo;referee&rdquo; box.</p>' +
                '<p><strong>Category lead for</strong> lets a staff member lead one or more schedule categories: new schedule items in those categories list that person as lead automatically. You can still remove them from any single item. Leading a category does not grant any permission by itself.</p>' +
                '<p>The staff table shows each person\'s <strong>Role</strong>, the categories they <strong>Lead</strong>, and a check or cross under <strong>Can Manage</strong>, <strong>Attendance</strong>, <strong>Schedule</strong>, and <strong>Feast</strong>. Anyone can see who is on staff; only people who can manage the event or its attendance can add, edit, or remove staff. Your staff see their roles, and the schedule items they lead, in a <strong>What I&rsquo;m Running</strong> card on their own profile (see <a href="#help/viewing-profile" class="orkdoc-xref" data-doc="viewing-profile">Viewing Your Profile</a>).</p>' +
                '<h3>Admission Tiers and Tickets</h3>' +
                '<p>In <strong>Edit Details</strong>, the <strong>Admission &amp; Fees</strong> section takes as many tiers as you need, each with its own price. Add a ticket link there too, and visitors get a <strong>Buy Tickets</strong> button (or your own label) right in the event\'s Fees card. The tiers are also the ticket types you choose from when you record a payment (see <a href="#help/event-payments" class="orkdoc-xref" data-doc="event-payments">Event Payments &amp; Paid Tickets</a>).</p>' +
                '<h3>Planning the Feast</h3>' +
                '<p>Feast and food are part of the schedule: a feast item is a schedule item in the <strong>Feast and Food</strong> category. Click <strong>Add Feast Item</strong> on the <strong>Feast</strong> tab and fill in the time and place along with:</p>' +
                '<ul>' +
                '<li><strong>Menu</strong> &mdash; what is being served</li>' +
                '<li><strong>Cost</strong> &mdash; the price of the meal (shown as "Free" when it is zero)</li>' +
                '<li><strong>Dietary</strong> &mdash; tick options such as Vegetarian Option, Vegan Option, Gluten-Free Option, Kosher, or Halal</li>' +
                '<li><strong>Contains Allergens</strong> &mdash; tick the allergens in the food (Dairy, Eggs, Fish, Shellfish, Tree Nuts, and more); they show as warning tags on the meal</li>' +
                '</ul>' +
                '<p>Each meal appears as a card on the Feast tab, and feast items on the Schedule tab show a small scroll icon when they have a menu.</p>' +
                '<h3>Dietary Summary</h3>' +
                '<p><strong>Who is counted:</strong> everyone who RSVP&rsquo;d <strong>Going</strong>, everyone with a paid ticket, and everyone who has been signed in to that date. <strong>Interested</strong> RSVPs are not counted. People in the list who have never filled in their dietary profile are included, in the count of players with no preferences set.</p>' +
                '<p>People who can manage the feast see a <strong>Dietary Summary</strong> card on the Feast tab. It totals the dietary preferences that checked-in and RSVP\'d players have set on their profiles &mdash; <strong>Diet</strong> (such as Vegetarian, Vegan, Halal, or Kosher), <strong>Won\'t Eat</strong> (such as No Pork or No Shellfish), and <strong>Allergens</strong> split into Severe and Mild &mdash; and shows how many players have no restrictions or have not set preferences. Players who opted in to sharing their name are listed under <strong>Named Attendees (opted in)</strong>. Print the summary or download it as CSV for the kitchen.</p>' +
                '<h3>History: Who Changed What</h3>' +
                '<p>People who can manage the event see a <strong>History</strong> list on the <strong>Admin Tasks</strong> tab. It shows edits to the event&rsquo;s details, dates, fees, links, schedule and staff, and when it was published, cancelled or postponed. Each entry says who made the change and when, with the old and new values. Click <strong>Show older changes</strong> to go further back. When changing the dates moves the schedule along with them, the history shows the new dates but does not list each item that moved.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Encourage attendees to fill in the Dietary Preferences card on their profile before the event. Their answers carry to every feast they RSVP to or sign in at.</blockquote>'
            },
            {
              id: 'event-schedule-board',
              title: 'The Event Schedule Board',
              audience: 'player',
              related: ['event-planning', 'events-overview', 'creating-events'],
              body:'<h2>The Event Schedule Board</h2>' +
                '<p>The <strong>Schedule</strong> tab on every event page can be shown two ways. Use the <strong>Board</strong> and <strong>List</strong> buttons at the top to switch.</p>' +
                '<h3>Reading the Board</h3>' +
                '<ul>' +
                '<li>All of the event\'s days appear side by side, with each item color-coded by its category.</li>' +
                '<li>The category legend doubles as a filter &mdash; click a category to show or hide it.</li>' +
                '<li>During the event, a line marks the current time, and a <strong>Now</strong> / <strong>Next</strong> strip above both the board and the list shows what is happening and what is coming up.</li>' +
                '<li>Click any item to see its details in a popup, including its location and leads.</li>' +
                '<li>Long administrative and feast items (six hours or more, such as troll, gate, or tavern) are drawn as narrow rails down the side of their day so they don\'t squeeze everything else.</li>' +
                '</ul>' +
                '<h3>Sharing the Schedule</h3>' +
                '<ul>' +
                '<li><strong>Copy link</strong> &mdash; copies a link that opens the schedule in the exact view you are looking at.</li>' +
                '<li><strong>Share as image</strong> &mdash; makes a picture of the board to post: <strong>Download PNG</strong> for every day, or download or copy a single day, which is laid out wider so it reads well on a phone.</li>' +
                '</ul>' +
                '<h3>Quick Schedule Mode (Organizers)</h3>' +
                '<p>People who can manage the schedule see a <strong>Quick schedule mode</strong> button.</p>' +
                '<ol>' +
                '<li><strong>Quick schedule mode</strong> &mdash; click it to start typing items straight onto the board.</li>' +
                '<li>Type your items. Changes save as you go, with <strong>Undo</strong> and <strong>Redo</strong> if you need them.</li>' +
                '<li><strong>Done</strong> &mdash; click it when you are finished. There is no separate publish step.</li>' +
                '</ol>' +
                '<p>A single typed line can carry the whole item. For example:</p>' +
                '<p><code>sat 10-11:30a Ditch #bg @Luna at North Field "Bring a shield"</code></p>' +
                '<p>That reads as Saturday, 10:00 to 11:30 AM, titled Ditch, in the Battlegame category, led by Luna, at North Field, with a description. Evening activities like <code>feast 7-9</code> are read as PM. You can also write things like <code>all day</code>, <code>all weekend</code>, <code>Sat 9a to Sun 2p</code>, <code>9a Troll until 5p</code>, <code>every day</code>, or several items in one line separated by semicolons. The <strong>Schedule entry help</strong> panel lists everything it understands, with examples.</p>' +
                '<p>On the board you can also drag items to move them, drag an edge to resize, select several at once, duplicate, and copy and paste.</p>' +
                '<h3>Starting Faster</h3>' +
                '<ul>' +
                '<li><strong>Paste lines of text</strong> &mdash; paste a list (for example, a Discord post), check the <strong>Preview</strong>, and click <strong>Add all</strong>.</li>' +
                '<li><strong>Start from a past event</strong> &mdash; copy another event\'s schedule in as a starting point.</li>' +
                '<li><strong>Copy schedule as text</strong> &mdash; copy the schedule out as plain lines.</li>' +
                '</ul>' +
                '<p>When a schedule is empty, organizers see <strong>Build the schedule</strong> and <strong>Start from a past event</strong> buttons to get going.</p>' +
                '<h3>Planning on a Laptop, Using It on a Phone</h3>' +
                '<p>Everything lives on the event page, so you can build the schedule, staff, and feast at a laptop and your staff and guests open the same page in a phone browser on the day. <strong>Share as image</strong> makes a single-day picture laid out wider so it reads well on a phone. On a phone-width screen the schedule opens on <strong>List</strong> by default (the list becomes stacked cards), and if you switch to <strong>Board</strong> it shows one day at a time rather than all days. These behaviours are built into the page; how comfortable they feel on your particular phone has not been tested for every device, so try the page on your own phone before the event. For the gate, see <a href="#help/running-first-event" class="orkdoc-xref" data-doc="running-first-event">Running Your First Event</a>.</p>' +
                '<h3>Working Together</h3>' +
                '<p>Several organizers can edit at once. If someone else changed or deleted an item since you loaded it, the board tells you instead of overwriting their work. Overlapping items get conflict badges so clashes are easy to spot.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Category leads set on the Staff tab are filled in automatically when you add an item in that category. See <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning: Schedule, Staff &amp; Feast</a>.</blockquote>'
            },
            {
              id: 'event-signin-links',
              officer: true,
              title: 'Event Sign-In Links & QR Codes',
              audience: 'officer',
              since: '3.5.3',
              related: ['gate-mode', 'rsvp-attendance', 'park-attendance', 'how-attendance-works', 'amtgard-classes'],
              body:'<h2>Event Sign-In Links &amp; QR Codes</h2>' +
                '<p>Instead of typing in every player, you can let players sign themselves in by scanning a QR code. Players scan, log in, pick their class, and their credits are recorded automatically.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>No signal at the site?</strong> Scanning needs a phone connection for both you and the player. At a no-signal campsite, plan on a paper sign-in sheet and type it in afterward with <strong>Add Attendance</strong> on the Attendance tab. Entries typed in later are still credited to the event.</blockquote>' +
                '<h3>Making an Event Sign-In Link</h3>' +
                '<ol>' +
                '<li>On the event\'s <strong>Attendance</strong> tab, click <strong>Sign-In Link</strong>. (You need to be able to manage the event\'s attendance, and sign-ins must be open &mdash; that is, within 24 hours of the start or later.)</li>' +
                '<li>Enter the <strong>Credits per sign-in</strong>. This is set per link, so you can make a 1-credit link for one day and a different one for another.</li>' +
                '<li>Click <strong>Generate</strong>. Copy the URL with <strong>Copy</strong>, or click <strong>QR</strong> to show a <strong>Scan to Sign In</strong> code you can display or download as an image.</li>' +
                '</ol>' +
                '<p>An event sign-in link expires 24 hours after the event ends, and stops working if the event is cancelled. Once the event has ended, new links can no longer be generated. The <strong>Active Links</strong> list in the same window shows every live link with its expiry time and credits, and lets you revoke one early.</p>' +
                '<h3>Park Sign-In Links</h3>' +
                '<p>Park officers can make the same kind of link for a park day:</p>' +
                '<ol>' +
                '<li><strong>Enter Attendance</strong> &mdash; open the park\'s attendance window.</li>' +
                '<li><strong>Sign-in Link</strong> &mdash; open that tab.</li>' +
                '<li><strong>Duration (hrs)</strong> and <strong>Credits</strong> &mdash; set how long the link lasts (default 3 hours) and what each sign-in earns.</li>' +
                '<li><strong>Generate</strong> &mdash; click it to make the link.</li>' +
                '</ol>' +
                '<p>Park links can be copied, shown as a QR code, or revoked with <strong>Revoke</strong>, and also appear under Active Links.</p>' +
                '<h3>What Players See</h3>' +
                '<ul>' +
                '<li>A logged-in player who opens the link picks the class to sign in as. Each class shows their current level and how many credits until the next one (for example, "Warrior &middot; L4 &middot; 5 to L5").</li>' +
                '<li>Someone who is not logged in sees a card naming the park or event, its kingdom, the credits, and roughly how long the link is good for, with a <strong>Log in</strong> button that brings them back to the link afterwards.</li>' +
                '<li>Posted in Discord or another chat app, the link unfurls as that same card. An expired or invalid link says it is unavailable.</li>' +
                '<li>A player who has already signed in through the link can come back and change their class without earning a second credit.</li>' +
                '</ul>' +
                '<h3>Self-Registration QR for Newcomers</h3>' +
                '<p>For brand-new players who don\'t have an ORK account yet, park officers can use a self-registration code:</p>' +
                '<ol>' +
                '<li><strong>Create Player</strong> &mdash; open it on the park\'s Players tab, then use <strong>Self Registration</strong> inside that window.</li>' +
                '<li><strong>Self Registration</strong> &mdash; click it to show the code.</li>' +
                '<li>The newcomer scans the code on their own phone and creates their account.</li>' +
                '</ol>' +
                '<p>They are checked in on the spot with a Color credit for today, so they show up in active player lists. You can change the class later.</p>' +
                '<p><strong>What &ldquo;Color&rdquo; means:</strong> Color is the catch-all class for people who do not (yet) take part in the combat classes (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>). The ORK uses it for the first credit because a brand-new player has not picked a class. You do not have to change it, but once they play a real class, their later sign-ins record that class. To fix the first credit, open the park&rsquo;s attendance list and use the edit button on that row, as described under Reviewing and Fixing Sign-Ins below.</p>' +
                '<p><strong>Self Registration or Create Player?</strong> First search for the person so you do not make a duplicate. If they are standing next to you with a phone and signal, use Self Registration (they type their own details). If they have no phone or no signal, or you are entering them from a paper list, use Create Player and enter the details yourself. Both are on the park&rsquo;s Players tab and need park officer authority; see <a href="#help/park-new-players" class="orkdoc-xref" data-doc="park-new-players">Getting a New Player Started</a> for the full steps.</p>' +
                '<ul>' +
                '<li>The code runs on a countdown timer (about 15 minutes) and can only be used once. When it expires, click <strong>Regenerate</strong> for a fresh one.</li>' +
                '<li>Someone who already has an account and scans it is told they don\'t need to register again.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Do not distribute the self-registration QR code. It is designed for in-person registration only &mdash; show it on your own screen rather than posting it.</blockquote>' +
                '<h3>Newcomers With No Account at an Event</h3>' +
                '<p>Use <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a>: click <strong>New player</strong>, choose the park they are joining, and let them scan the code with their own phone. Anyone who can take the event&rsquo;s attendance can do this, with no park officer needed. When they finish, they appear on your screen to be checked in, and that check-in gives them their first credit, at your event.</p>' +
                '<p><strong>Do not use the park&rsquo;s own Self Registration code for this</strong> unless you have to. That one is made from a park&rsquo;s Players tab by an officer of the park, and it gives the newcomer a <strong>park</strong> credit for today, not a credit for your event; you would still need to check them in to the event. If a newcomer has no phone, a park officer can add them with <strong>Create Player</strong> on the park&rsquo;s Players tab, and you then check them in as usual.</p>' +
                '<h3>Gate Day Walkthrough (Phone)</h3>' +
                '<p>These steps are for letting players sign themselves in. To check people in yourself, take payments or watch for missing waivers, use <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a>. You can do both at once: Gate Mode shows people who scanned the code as <strong>Here</strong>.</p>' +
                '<ol>' +
                '<li><strong>Before the event</strong> &mdash; the <strong>Sign-In Link</strong> button only works once sign-ins are open (24 hours before the start) and the server will refuse an earlier request. You cannot make or print the QR code weeks ahead. Plan to generate it the morning of, or the night before, from a phone or laptop on the event page.</li>' +
                '<li><strong>At the gate</strong> &mdash; open the event, then the <strong>Attendance</strong> tab, click <strong>Sign-In Link</strong>, enter the credits, click <strong>Generate</strong>, then <strong>QR</strong>. Hold the phone up, or download the QR image and print it or show it on a second device.</li>' +
                '<li><strong>Players scan</strong> &mdash; they log in, pick a class, and are signed in. Each player can sign in once per event date (see below).</li>' +
                '<li><strong>If there is no signal</strong> &mdash; the QR code and the player&rsquo;s sign-in both need a connection, so a dead spot defeats self sign-in. Fall back to checking people in yourself: use Gate Mode, or on the <strong>Attendance</strong> tab use <strong>Add Attendance</strong> (Player, Class, Credits), or use the check-in buttons on the <strong>RSVPs</strong> tab. All of these need a connection for you too, so you can also keep a paper list and enter it when you are back in range; entries are still credited to the event&rsquo;s dates (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>). Download the QR image and the RSVP list (CSV or print) beforehand so you have them offline.</li>' +
                '</ol>' +
                '<h3>Multi-Day Events and Credits</h3>' +
                '<p>A sign-in link belongs to the event date (occurrence) you made it from, and a player can sign in <strong>once</strong> per occurrence; a second scan only lets them change their class. A link also lasts until 24 hours after the event ends. The credits you enter (up to 10) are what each sign-in earns, so for a two-day campout set the number you want the whole weekend to be worth, for example 2 for two days, or make one occurrence per day if you want separate daily credits. <strong>How sign-ins are dated:</strong> a QR or link sign-in is dated to the start date of the occurrence the link was made from, whatever day the player actually scans. A check-in typed by staff (Add Attendance or the RSVP check-in buttons) is dated to today while the event is running, otherwise to the event&rsquo;s first day (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>). For a one-occurrence two-day campout the two rules can put the same person on different dates, but each person is still credited once per occurrence and the credit amount is the same. If you want each day to stand on its own date, make one occurrence per day. Credits are counted toward class levels like any other attendance (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>). Check your kingdom&rsquo;s rules for how many credits an event day is worth.</p>' +
                '<h3>Gate Staff and Phones</h3>' +
                '<p>The sign-in page and event page are web pages that open in a phone browser. Gate staff need their own ORK accounts, and you add them under <strong>Staff</strong> with <strong>Can manage attendance</strong> ticked (see <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning: Schedule, Staff &amp; Feast</a>). With that power they can use <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a>, generate sign-in links, add attendance, record payments, use the RSVP check-in buttons, and see the RSVPs tab. Staff without it see the event like any player.</p>' +
                '<h3>Reviewing and Fixing Sign-Ins</h3>' +
                '<p>Self sign-ins land in the same <strong>Attendance</strong> tab list as anyone you type in, so you can watch the count there and confirm it against the <strong>Attendance Report</strong>. If someone picked the wrong class, people who can manage the event&rsquo;s attendance can use the edit button on that row (tooltip <strong>Edit class &amp; credits</strong>) to open <strong>Edit Attendance</strong> and change the <strong>Class</strong>, <strong>Credits</strong>, or <strong>Online?</strong>. The player can also reopen their own link and change their class.</p>'
            },
            {
              id: 'gate-mode',
              officer: true,
              title: 'Gate Mode',
              audience: 'officer',
              since: '3.5.9',
              related: ['event-payments', 'event-signin-links', 'rsvp-attendance', 'event-planning', 'running-first-event'],
              body: '<h2>Gate Mode</h2>' +
                '<p>Gate Mode is one screen for the people working an event&rsquo;s gate or troll booth. Find a player, see at a glance whether anything needs attention (waiver, ban, payment), record what they paid, and check them in. It works on a phone, a tablet or a laptop, and several people can use it at once.</p>' +
                '<h3>Who Can Use It</h3>' +
                '<p>Anyone who can take the event&rsquo;s attendance: officers with create access over the event, and event staff with <strong>Can manage attendance</strong> or <strong>Can manage event details</strong> ticked (see <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning: Schedule, Staff &amp; Feast</a>). Each person signs in with their own ORK account, so every check-in and payment shows who recorded it.</p>' +
                '<h3>Opening It</h3>' +
                '<p>Open the event page and click <strong>Gate Mode</strong>. The button is on the <strong>Attendance</strong> and <strong>RSVPs</strong> tabs, and also at the top of the page from 24 hours before the start until the last day is over. <strong>Back</strong> returns you to the event page.</p>' +
                '<p>You can open Gate Mode from those tabs earlier to record payments made in advance. Check-in itself opens 24 hours before the event starts, and a message at the top says when.</p>' +
                '<h3>Reading the Screen</h3>' +
                '<ul>' +
                '<li><strong>Here</strong> &mdash; how many people are checked in.</li>' +
                '<li><strong>Expected</strong> &mdash; people not here yet who RSVP&rsquo;d Going, hold a paid ticket, or have just registered at the gate. Interested RSVPs are not counted.</li>' +
                '<li><strong>Recorded</strong> &mdash; the total of the payments recorded, leaving out voided ones.</li>' +
                '<li><strong>Not here yet</strong>, <strong>Here</strong> and <strong>Everyone</strong> &mdash; choose who the <strong>Arrivals</strong> list shows.</li>' +
                '</ul>' +
                '<p>Small tags mark people who are <strong>Banned</strong>, a <strong>New player</strong>, have <strong>No waiver</strong>, have <strong>Paid</strong> (or <strong>Paid, no RSVP</strong>), are only <strong>Interested</strong>, or are already <strong>Here</strong>.</p>' +
                '<h3>Checking Someone In</h3>' +
                '<ol>' +
                '<li>Tap their name in the list, or type at least two letters in <strong>Find anyone by name</strong>. The search covers every player in the ORK, not just the RSVP list, starting with the host park, then the kingdom, then everyone else. Inactive players are included, and checking one in makes them active again.</li>' +
                '<li>Read the colored band at the top of their card: <strong>Good to go</strong>; <strong>Check: waiver</strong>, <strong>Check: payment</strong> or both; <strong>Already here</strong>; or <strong>Stop: banned</strong>. &ldquo;Payment&rdquo; appears only when the event has admission fees set up and nothing is recorded for that player.</li>' +
                '<li>If they are paying now, record it (see <a href="#help/event-payments" class="orkdoc-xref" data-doc="event-payments">Event Payments &amp; Paid Tickets</a>).</li>' +
                '<li>Check the <strong>Class</strong>, which is filled in with the class they last played, and the <strong>Credits</strong>, which start at 1 for each person.</li>' +
                '<li>Click <strong>Check in</strong>. The card closes, ready for the next person.</li>' +
                '</ol>' +
                '<p>Made a mistake? Click <strong>Undo</strong> in the message that appears for ten seconds, or open their card again and click <strong>Undo check-in</strong>.</p>' +
                '<p>The waiver and payment warnings are reminders. They do not stop you checking someone in, so follow your event&rsquo;s own policy. Check-ins are dated by the same rule as the rest of the event page (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>), and a player can be checked in only once per event date, even if they also scan the sign-in QR code.</p>' +
                '<h3>Banned Players</h3>' +
                '<p>A player who is banned or currently suspended is shown in red with the words <strong>Contact a member of the monarchy immediately</strong>. When the suspension has an end date, the card shows it.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Do not let them in without the monarchy&rsquo;s say.</strong> The check-in button takes a second tap (<strong>Banned. Tap again if the monarchy agreed</strong>), so that it cannot happen by accident. Tap it again only once a member of the monarchy has said yes.</blockquote>' +
                '<h3>Newcomers With No ORK Account</h3>' +
                '<ol>' +
                '<li>Search for them first, in case they already have a record.</li>' +
                '<li>Click <strong>New player</strong>, choose the <strong>Park they are joining</strong> (the host park is listed first, then the other parks of the event&rsquo;s kingdom), and click <strong>Show the code</strong>.</li>' +
                '<li>They scan the code with their own phone and create their account. If they cannot scan it, use <strong>Copy the link instead</strong>.</li>' +
                '<li>They see a welcome page to show you, and a message on your screen says they have just registered. Click <strong>Open</strong> and check them in.</li>' +
                '</ol>' +
                '<p>Each code works for one person and for 15 minutes; click <strong>Another new player</strong> for the next one. Someone who registers this way gets their first credit when you check them in to the event, not before. The class starts as <strong>Color</strong> for them, and you can change it.</p>' +
                '<h3>Several People at Once</h3>' +
                '<p>Every device at the gate updates every few seconds, so two people can work two lines. The chip beside the event name reads <strong>Live</strong> when all is well. <strong>No connection</strong> means your screen may be out of date: nothing counts as recorded until the screen says so. If a request fails, try it again; the same payment sent twice is recorded once.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Gate Mode needs a connection.</strong> It does not work offline. If your site has no signal, keep a paper list and enter it later; check-ins entered after the event are still credited to its dates. Print the RSVP list beforehand so that you have it with you.</blockquote>' +
                '<h3>Cancelled Events, Past Events and Legends</h3>' +
                '<ul>' +
                '<li>When an event is cancelled, check-in closes, but payments can still be recorded or voided.</li>' +
                '<li>After the event is over, you can still check in people you missed and correct payments, but you cannot register new players.</li>' +
                '<li>Legends (In Memoriam) cannot be checked in or have payments recorded.</li>' +
                '</ul>'
            },
            {
              id: 'event-payments',
              officer: true,
              title: 'Event Payments & Paid Tickets',
              audience: 'officer',
              since: '3.5.9',
              related: ['gate-mode', 'rsvp-attendance', 'creating-events', 'event-planning'],
              body: '<h2>Event Payments &amp; Paid Tickets</h2>' +
                '<p>Officers and event staff can keep a log of who has paid for an event, what they paid for, how much, and how. You can add to it at the gate or weeks ahead, as pre-registrations come in.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>The ORK does not take payment.</strong> It only records money you collected yourself, in cash or through your own payment service. Nothing is charged or refunded here.</blockquote>' +
                '<h3>Who Can See and Record Payments</h3>' +
                '<p>The people who can take the event&rsquo;s attendance: officers with create access over the event, and event staff with <strong>Can manage attendance</strong> or <strong>Can manage event details</strong> ticked. A player sees that they hold a ticket themselves, but other players are not shown who has paid.</p>' +
                '<h3>Before You Start: Ticket Types</h3>' +
                '<p>The ticket types come from the <strong>Admission &amp; Fees</strong> section of <strong>Edit Details</strong> (see <a href="#help/creating-events" class="orkdoc-xref" data-doc="creating-events">Creating Events</a>). Add your tiers there first, such as Adult, Child or Feast, so that staff can pick one with its price filled in. For anything else, use <strong>Something else</strong> and type what it was for and the amount.</p>' +
                '<h3>Recording a Payment Ahead of Time</h3>' +
                '<ol>' +
                '<li>Open the <strong>RSVPs</strong> tab. For someone on the list, click <strong>Mark paid</strong> in the <strong>Paid for</strong> column. For someone who has not RSVP&rsquo;d, click <strong>Add Paid Ticket</strong> and search for them by name.</li>' +
                '<li>Use <strong>+</strong> and <strong>&minus;</strong> to set how many of each ticket they bought. Change the amount if they paid a different price; the box is the price of <strong>each</strong> ticket.</li>' +
                '<li>Choose <strong>How did they pay?</strong>: Cash, Card, Online or Other. Online is selected to begin with.</li>' +
                '<li>Check the total on the button, then click it to record the payment.</li>' +
                '</ol>' +
                '<p>The <strong>Paid for</strong> column then lists their tickets, and the button reads <strong>Edit</strong>.</p>' +
                '<h3>Recording a Payment at the Gate</h3>' +
                '<p>In <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a>, open the player&rsquo;s card and tap a ticket type. Tap it again to add another; after five it goes back to none. Adjust the amount if you need to, choose Cash, Card, Online or Other (your last choice stays selected), and click the <strong>Record</strong> button, which shows the total.</p>' +
                '<h3>Someone Who Paid but Has Not RSVP&rsquo;d</h3>' +
                '<p>Recording a payment never RSVPs for the player. They are listed under <strong>Paid, no RSVP</strong> on the RSVPs tab, which only officers and event staff see, and are not part of the public RSVP counts. The player gets a notification and a <strong>Join the RSVP list</strong> button on the event page and on their own profile. They are counted in the feast <strong>Dietary Summary</strong>, and are told if the event is cancelled or postponed.</p>' +
                '<h3>Fixing a Mistake</h3>' +
                '<p>Click <strong>Void</strong> beside the payment, either on the player&rsquo;s card or in the log. A voided payment no longer counts, but stays in the log crossed out with the name of the person who voided it. Click <strong>Restore</strong> to bring it back. A payment cannot be edited, so to correct an amount or method, void it and record it again.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Payments are never deleted.</strong> An event date with any payment in its log, even a voided one, cannot be deleted. Cancel it instead.</blockquote>' +
                '<h3>Totals and the Log</h3>' +
                '<p>In Gate Mode, open the <strong>Payments</strong> tab for totals by ticket type and by method, and for the full log with the time and the name of whoever recorded each payment. <strong>Download the log (CSV)</strong> saves it for your treasurer, including voided payments, which are marked in the last column. Leave those out when you add up the file. The CSV export on the RSVPs tab also has a <strong>Paid for</strong> column, without amounts.</p>'
            },
            {
              id: 'running-first-event',
              title: 'Running Your First Event: Start to Finish',
              audience: 'player',
              related: ['creating-events', 'event-planning', 'event-schedule-board', 'rsvp-attendance', 'event-signin-links', 'gate-mode', 'event-payments', 'events-overview', 'kingdom-events', 'weather', 'creating-tournament'],
              body:'<h2>Running Your First Event: Start to Finish</h2>' +
                '<p>This is the whole job in the order you will do it. Each step links to the article with the details. You can build everything at a laptop; the event page also opens in a phone browser, so your gate staff can use it on the day. This guide is written for the person running the event (the autocrat), who may not be an officer. Each step says whether you can do it yourself with staff powers or need an officer.</p>' +
                '<h3>1. Get Set Up</h3>' +
                '<p>You do not need to be an officer to <em>run</em> an event, but someone with officer authority has to <em>create</em> it. Ask your park or kingdom officer to create the event and add you under <strong>Staff</strong> as Autocrat with all four powers ticked (see <a href="#help/creating-events" class="orkdoc-xref" data-doc="creating-events">Creating Events</a>). <strong>Needs an officer.</strong></p>' +
                '<h3>2. Create It</h3>' +
                '<p>Add the name, dates, and Host Park, then <strong>Create Event</strong> or <strong>Save as Draft</strong>. Fill in <strong>Edit Details</strong>: description, fees, location, links. <strong>Creating needs an officer; editing details you can do yourself</strong> once you are on Staff with <strong>Can manage event details</strong>.</p>' +
                '<h3>3. Publish</h3>' +
                '<p>A draft is hidden from members. Click <strong>Publish</strong> on the event page when you are ready for people to see it and RSVP. <strong>Do it yourself</strong> with the event-details power; if you do not see the button, ask the officer who created the event.</p>' +
                '<h3>4. Staff</h3>' +
                '<p>On the <strong>Staff</strong> tab add your helpers and tick only the powers they need (see <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning</a>). <strong>Do it yourself</strong> if you hold the staff powers; otherwise ask your officer.</p>' +
                '<h3>5. Schedule and Feast</h3>' +
                '<p>Build the day on the <strong>Schedule</strong> tab (the <a href="#help/event-schedule-board" class="orkdoc-xref" data-doc="event-schedule-board">Board</a> lets you type items quickly) and add meals on the <strong>Feast</strong> tab. <strong>Do it yourself</strong> with the schedule and feast powers.</p>' +
                '<h3>6. RSVPs and Headcount</h3>' +
                '<p>Share the event link (<strong>Share</strong> button) and ask people to RSVP. Use the <strong>RSVPs</strong> tab and the feast <strong>Dietary Summary</strong> for numbers (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>). If people pay ahead, mark them paid on the same tab as the money comes in (see <a href="#help/event-payments" class="orkdoc-xref" data-doc="event-payments">Event Payments &amp; Paid Tickets</a>).</p>' +
                '<h3>7. The Gate</h3>' +
                '<p>Within 24 hours of the start, open <a href="#help/gate-mode" class="orkdoc-xref" data-doc="gate-mode">Gate Mode</a> from the event page. It is one screen for finding players, seeing who has no waiver or has not paid, recording payments, registering newcomers and checking people in. If you would rather have players sign themselves in, make a sign-in link and QR code (see <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a>). You can use both.</p>' +
                '<p>Gate staff need their own ORK accounts and the <strong>Can manage attendance</strong> power. <strong>Do it yourself</strong> with that power.</p>' +
                '<h3>8. The Day After: Close-Out Checklist</h3>' +
                '<ol>' +
                '<li>Open the <strong>Attendance</strong> tab and add anyone who missed the scan (<strong>Add Attendance</strong>: Player, Class, Credits). Late entries are credited to the event&rsquo;s dates.</li>' +
                '<li>Fix wrong classes or credits with the edit button on a row, including staff who should get credit.</li>' +
                '<li>Click <strong>Attendance Report</strong> to review who was credited.</li>' +
                '<li>If you recorded payments, open Gate Mode, choose the <strong>Payments</strong> tab and download the log for your treasurer.</li>' +
                '<li>Revoke any sign-in links still live, if you want sign-ins closed now. They expire on their own 24 hours after the event ends, so this is optional. Revoke at once if the QR was posted publicly (a link only works for someone who is logged in and picks a class, but anyone with the link could sign in from home), or if you want attendance closed before the 24 hours run out.</li>' +
                '<li>There is nothing else to publish or close; credits are recorded as each sign-in is saved. Tell your park or kingdom officers when it is done if they keep their own attendance records.</li>' +
                '</ol>' +
                '<h3>Also Consider</h3>' +
                '<ul>' +
                '<li><strong>If it has to be called off.</strong> Do not delete the event or hide it as a draft. Use <strong>Cancel or Postpone</strong> on the <strong>Admin Tasks</strong> tab, so that everyone who RSVP&rsquo;d or paid is notified (see <a href="#help/creating-events" class="orkdoc-xref" data-doc="creating-events">Creating Events</a>).</li>' +
                '<li><strong>The kingdom calendar.</strong> A park event also shows in the kingdom&rsquo;s Events tab and calendar view, and people can subscribe to the kingdom calendar in their own calendar app (see <a href="#help/kingdom-events" class="orkdoc-xref" data-doc="kingdom-events">Kingdom Events &amp; Calendar</a>). Nothing extra to do.</li>' +
                '<li><strong>A tournament.</strong> The tournament tools are limited right now: there is no Tournaments button on event pages and the setup pages cannot yet run matches or record results. A tournament is not part of the event job in the ORK today; plan it on paper or in your own tools (see <a href="#help/creating-tournament" class="orkdoc-xref" data-doc="creating-tournament">Creating a Tournament</a>).</li>' +
                '<li><strong>Weather and lightning.</strong> Check the forecast for the event and agree who calls a hold before the first match (see <a href="#help/weather" class="orkdoc-xref" data-doc="weather">Weather Forecasts &amp; Safety</a>, including its lightning section).</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Running it again next year? Use <strong>Copy from past event</strong> when you create it to bring the schedule, staff, and feast along.</blockquote>'
            }
          ]
        },
        {
          id: 'attendance',
          title: 'Attendance',
          icon: 'fas fa-clipboard-check',
          articles: [
            {
              id: 'how-attendance-works',
              title: 'How Attendance Works',
              audience: 'player',
              related: ['park-attendance', 'amtgard-classes', 'attendance-reports', 'event-signin-links'],
              body:'<h2>How Attendance Works</h2>' +
                '<p><strong>In one line:</strong> 1 credit = 1 day you play a class. Each day you attend is recorded as one entry, worth 1 credit, and the credit goes to the class you played that day.</p>' +
                '<p>Attendance tracking is a fundamental part of the ORK system. Every time a player participates in Amtgard &mdash; whether at a regular park day, a kingdom event, or a special gathering &mdash; that participation can be recorded as an attendance entry.</p>' +
                '<h3>What Gets Recorded</h3>' +
                '<p>Each attendance entry captures:</p>' +
                '<ul>' +
                '<li><strong>Player</strong> &mdash; who attended (selected by persona search)</li>' +
                '<li><strong>Date</strong> &mdash; the date of attendance</li>' +
                '<li><strong>Class Played</strong> &mdash; the Amtgard class the player participated as</li>' +
                '<li><strong>Credits</strong> &mdash; the number of credits earned (defaults to 1)</li>' +
                '<li><strong>Park / Kingdom</strong> &mdash; where attendance was recorded</li>' +
                '<li><strong>Event</strong> &mdash; optionally linked to a specific event</li>' +
                '</ul>' +
                '<h3>Entry Points</h3>' +
                '<p>There are three main places where attendance is recorded:</p>' +
                '<ul>' +
                '<li><strong>Park Attendance</strong> &mdash; The most common method. Park officers click <strong>Enter Attendance</strong> on the park profile and add players for a park day (see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>).</li>' +
                '<li><strong>Kingdom Attendance</strong> &mdash; Kingdom-level officers can record attendance for kingdom-wide activities.</li>' +
                '<li><strong>Event Attendance</strong> &mdash; Event managers can record attendance for specific events. Sign-ins open 24 hours before the event starts.</li>' +
                '</ul>' +
                '<p>Players can also record <em>themselves</em>. An officer makes a <strong>sign-in link</strong> (shown as a QR code), and each player scans it, logs in and picks their class. A brand-new player can scan a <strong>Self Registration</strong> code to create an account and get their first credit. In the <strong>By</strong> column of a player\'s attendance list, those entries show how they were made instead of an officer\'s name.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Only officers with edit access to the park, kingdom or event can enter or change attendance. Players cannot add or change their own entries except by scanning an officer\'s sign-in link.</blockquote>' +
                '<h3>Credits</h3>' +
                '<p>A normal sign-in is worth <strong>1 credit</strong>. Credits go to the class the player signed in as, and they add up to class levels (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>).</p>' +
                '<h3>Visitors</h3>' +
                '<p>Players are recorded where they play, not only where they live. If you visit another park or kingdom, the officer there finds you with the Kingdom or Global search and records you at their park. The credit still counts toward your class levels, and your home park stays the same.</p>' +
                '<h3>Online Sign-Ins</h3>' +
                '<p>Many parks and kingdoms hold online gatherings, such as Discord hangouts or online arts days, alongside their in-person park days. Each sign-in can be marked as <strong>online</strong> when it is entered:</p>' +
                '<ul>' +
                '<li><strong>Entering attendance</strong> &mdash; The attendance forms on park, event, and player pages have an <strong>Online?</strong> switch. Everything you add while it is on is recorded as online. On a park, the switch turns on by itself when the date matches one of the park\'s online park days (you\'ll see the hint &ldquo;Online park day&rdquo;); you can always flip it.</li>' +
                '<li><strong>Sign-in links</strong> &mdash; When you create a sign-in link, the <strong>Online?</strong> switch decides whether everyone who signs in through it is recorded as online. Park sign-in links start with the switch <strong>on</strong>, with a reminder: &ldquo;Not for an online event? Disable this.&rdquo; Event sign-in links start with it off. Players who open an online link see <strong>Online sign-in</strong> on the sign-in page.</li>' +
                '<li><strong>Fixing mistakes</strong> &mdash; When editing an attendance entry, officers can switch the online setting on or off.</li>' +
                '</ul>' +
                '<p>Online sign-ins show a small wifi icon in attendance lists. They count exactly like in-person sign-ins for class credits, levels, and active status.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Kingdoms whose Corpora count only in-person attendance for voting can turn off the <strong>Count Online Attendance</strong> kingdom setting. When it is off, online sign-ins are left out of <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a> only. Class credits, active status, player records, other reports, and attendance history are not affected.</blockquote>' +
                '<h3>Why Attendance Matters</h3>' +
                '<p>Credits earned through attendance contribute directly to your <strong>class levels</strong>. As you accumulate credits in a class, your level in that class increases, unlocking new abilities in the game. Attendance also decides who counts as an active player in your park and kingdom (each kingdom sets its own attendance minimums), and who can vote where voting eligibility applies.</p>' +
                '<h4>Do Credits Earn Awards or Ladder Ranks?</h4>' +
                '<p>No award is given automatically for attendance. Ladder ranks are entered by an officer, usually after someone recommends you; the ORK does not add up credits toward them. Class levels do matter for Paragon: the highest level in a class (6th, 53 or more credits) is the starting point, but a Paragon is chosen by kingdom officers, not earned by a number (see <a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a>). Some kingdoms&rsquo; own rules (their Corpora) also expect a minimum amount of attendance for particular awards or offices. Those thresholds are not set or checked by the ORK, so ask your kingdom officers for the exact numbers.</p>' +
                '<h3>Checking Your Own Attendance</h3>' +
                '<p>Open your profile and click the <strong>Attendance</strong> tab. Each row shows the date, kingdom, park, event (if any), class, credits and who entered it. If a row is wrong or missing, tell a park officer. They can fix a wrong date, class or credit amount, or remove a duplicate.</p>' +
                '<h3>Common Questions</h3>' +
                '<ul>' +
                '<li><strong>I played but I am not on the list.</strong> Ask the officer who ran sign-in (usually the Prime Minister). Entries can be added for an earlier date. They need your persona, the date and the class you played.</li>' +
                '<li><strong>My class or credits are wrong.</strong> An officer can edit the entry. You do not need to sign in again.</li>' +
                '<li><strong>I signed in twice by accident.</strong> Scanning a sign-in link again will not give a second credit. It only lets you change your class for that day.</li>' +
                '<li><strong>I do not have an account yet.</strong> You cannot sign yourself up from the website. Ask an officer at your park to create your account, or to show you a Self Registration code to scan (see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>).</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Make sure your attendance is recorded each time you play. If you notice a missing entry, ask your park officers to add it.</blockquote>'
            },
            {
              id: 'amtgard-classes',
              title: 'Amtgard Classes',
              audience: 'player',
              related: ['how-attendance-works', 'bonus-credits', 'profile-sections'],
              body:'<h2>Amtgard Classes</h2>' +
                '<p>When attendance is recorded, each player selects the class they played that day. The ORK tracks these class credits over time to determine your class levels. Classes in Amtgard are designed so that each one brings a unique and valuable set of skills to the field which can be used as part of a team.</p>' +
                '<h3>Magic Users</h3>' +
                '<p>Magic Users have access to a broad array of magical abilities. They purchase spells from a point-based system, gaining new options at each level.</p>' +
                '<ul>' +
                '<li><strong>Bard</strong> &mdash; battlefield control, with a focus on enhancing allies while hindering enemies</li>' +
                '<li><strong>Druid</strong> &mdash; versatile support and fighting, with a focus on empowering allies and hindering enemies</li>' +
                '<li><strong>Healer</strong> &mdash; support and protection, with a focus on restoring and fortifying allies</li>' +
                '<li><strong>Wizard</strong> &mdash; powerful ranged offense and battlefield control, with a focus on damaging and disrupting enemies</li>' +
                '</ul>' +
                '<h3>Martial Classes</h3>' +
                '<p>Martial classes have fewer but more focused abilities, paired with expanded equipment availability including heavier armor, shields, and a wider range of weapons.</p>' +
                '<ul>' +
                '<li><strong>Anti-Paladin</strong> &mdash; aggressive front-line combat, with a focus on offense and disrupting enemies (reserved class; requires 6th level in at least one other class)</li>' +
                '<li><strong>Archer</strong> &mdash; ranged combat, with a focus on strategic use of enhanced arrows</li>' +
                '<li><strong>Assassin</strong> &mdash; high-mobility stealth-based play, with a focus on precision and hit-and-run tactics</li>' +
                '<li><strong>Barbarian</strong> &mdash; aggressive front-line fighting, with a focus on melee combat and endurance</li>' +
                '<li><strong>Monk</strong> &mdash; support and skirmishing, with a focus on melee combat and supporting allies</li>' +
                '<li><strong>Paladin</strong> &mdash; support and tank roles, with a focus on defense and healing (reserved class; requires 6th level in at least one other class)</li>' +
                '<li><strong>Scout</strong> &mdash; versatile support and control, with a focus on mobility and disruption</li>' +
                '<li><strong>Warrior</strong> &mdash; frontline combat and resilience, with a focus on durability and disruption</li>' +
                '</ul>' +
                '<h3>Other Classes</h3>' +
                '<ul>' +
                '<li><strong>Color</strong> &mdash; a catch-all class for members who do not participate in the combat portion of the game, but provide logistics, leadership, and support (e.g. water bearers, heralds, event organizers)</li>' +
                '<li><strong>Monster</strong> &mdash; a special class representing creatures from imagination or legend, playable only in games where the game designer and local monarch have given permission; your level determines which monsters you may portray</li>' +
                '<li><strong>Peasant</strong> &mdash; the default class for players who do not meet the garb requirement for any other class; limited to daggers and short weapons with no armor, shields, or abilities</li>' +
                '<li><strong>Reeve</strong> &mdash; the judges and referees of the game who ensure rules are followed and the game is run fairly; identified by a black-and-white sash or other high-visibility garb</li>' +
                '</ul>' +
                '<h3>Credits and Levels</h3>' +
                '<p>As you accumulate attendance credits in a class, your level in that class increases. A normal day\'s sign-in is worth one credit. Credits are counted <strong>per class</strong>: playing Warrior one week and Wizard the next builds each class separately. All classes gain new levels at the following rate:</p>' +
                '<ul>' +
                '<li><strong>1st Level</strong> &mdash; fewer than 5 credits</li>' +
                '<li><strong>2nd Level</strong> &mdash; 5 to 11 credits</li>' +
                '<li><strong>3rd Level</strong> &mdash; 12 to 20 credits</li>' +
                '<li><strong>4th Level</strong> &mdash; 21 to 33 credits</li>' +
                '<li><strong>5th Level</strong> &mdash; 34 to 52 credits</li>' +
                '<li><strong>6th Level</strong> &mdash; 53 or more credits</li>' +
                '</ul>' +
                '<p><strong>Bonus credits</strong> &mdash; class credits your kingdom or park grants for something other than attendance, such as answering a survey &mdash; also count toward these levels. They are not attendance. See <a href="#help/bonus-credits" class="orkdoc-xref" data-doc="bonus-credits">Bonus Credits</a>.</p>' +
                '<p>For example, a player with 11 Warrior credits is a 2nd-level Warrior, and one more credit makes them 3rd level (12 credits).</p>' +
                '<p>Another example: <strong>14 Warrior credits = a 3rd-level Warrior</strong>, because 14 falls in the 12 to 20 range. The table is <em>per class</em>, not a grand total: your 14 Warrior credits are not added to your Wizard credits. Your <strong>Class Levels</strong> tab on your profile lists every class you have credits in, with its credits and level; it is the place to see the full list, not just your top classes.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Levels are worked out from your total credits when you view them, so if an officer corrects or removes an attendance entry, your level follows. Your <strong>Class Levels</strong> tab, and the attendance entries behind it, are on your profile.</blockquote>' +
                '<p>Your current class levels are visible on your player profile under the <strong>Class Levels</strong> tab. Reaching the highest level in a class may qualify you for the distinction of <strong>Paragon</strong> &mdash; an award that can be bestowed on a player for consistently being an excellent example of their class in battlegames. Paragon is not automatic; it is granted by kingdom officers to players who look the part, role-play well, and are highly effective at playing their class. Paragons take the lead in teaching new players how to play their class.</p>' +
                '<h3>Portraying a Class</h3>' +
                '<p>While class names reflect a European-centric viewpoint, they do not define how you must portray them. You can play Barbarian or Warrior as a samurai, Healer as a necromancer, or Scout as a pirate. Your character is defined through your actions and behavior, not the name of your class. Older attendance records may show a &ldquo;flavor&rdquo; name in place of the class &mdash; for example, &ldquo;Plague Doctor&rdquo; for a Wizard. The underlying class is still what counts for credits. The current sign-in screens do not ask for a flavor name; you simply pick one of the classes above.</p>' +
                '<h3>Picking a Class at Sign-In</h3>' +
                '<p>When you sign in, or when an officer enters you, choose the class you actually played that day. The sign-in link page remembers your last class and offers a one-tap <strong>Sign In As</strong> button for it. If you picked the wrong one, ask an officer to edit the entry. If you already signed in with a link, you can reopen it the same day to change your class without earning a second credit.</p>' +
                '<ul>' +
                '<li>Not fighting and not in garb for a class? Officers usually enter <strong>Color</strong> (support and logistics) or <strong>Peasant</strong> (no class garb).</li>' +
                '<li>The ORK does not check the 6th-level requirement for <strong>Paladin</strong> or <strong>Anti-Paladin</strong> when attendance is entered. Your park\'s officers are the check, so do not choose a reserved class unless you have earned it.</li>' +
                '<li>If a class you expect is not in the sign-in list, ask your Prime Minister; the list can be changed only by ORK administrators.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Diversifying across multiple classes can make you a more versatile player, but focusing on one class helps you reach Paragon status faster.</blockquote>'
            },
            {
              id: 'attendance-reports',
              title: 'Attendance Reports',
              audience: 'player',
              related: ['attendance-roster-reports', 'reports-overview', 'how-attendance-works', 'population-explorer'],
              body:'<h2>Attendance Reports</h2>' +
                '<p>The ORK provides detailed attendance reports that help officers and players understand participation trends across kingdoms, parks, and events.</p>' +
                '<h3>Finding the Attendance Report</h3>' +
                '<p>Open the <strong>Reports</strong> tab on a park or kingdom page. The <strong>Attendance</strong> group offers <strong>Past Week</strong>, <strong>Past Month</strong>, <strong>Past 3 Months</strong>, <strong>Past 6 Months</strong>, <strong>Past 12 Months</strong> and <strong>All Time</strong>, plus <strong>Event Attendance</strong>. Some reports require you to be logged in. The same report works at park and kingdom level.</p>' +
                '<h3>The Attendance Report</h3>' +
                '<p>The attendance report gives you a quick read on how well a park or kingdom is doing:</p>' +
                '<ul>' +
                '<li><strong>Stats Cards</strong> &mdash; <strong>Unique Players</strong>, <strong>Avg / Week</strong>, <strong>Avg / Month</strong>, <strong>Trend</strong> (the most recent weeks compared with the weeks before; it needs at least 4 weeks of data), <strong>Peak Week</strong>, <strong>Active Parks</strong> and <strong>Total Weeks</strong>. Hover the <strong>?</strong> on a card for how it is calculated.</li>' +
                '<li><strong>Chart</strong> &mdash; attendance over time, with a <strong>Reading the Chart</strong> note beside it.</li>' +
                '<li><strong>Table</strong> &mdash; one row per date (with the kingdom and park shown too when you look at everything), with <strong>In-Person</strong>, <strong>Online</strong>, <strong>Total</strong> and <strong>Sign-ins</strong> columns. Click a column heading to sort.</li>' +
                '<li><strong>Previous</strong> and <strong>Next</strong> buttons move to the neighboring period, and <strong>Export CSV</strong> and <strong>Print</strong> are at the top.</li>' +
                '</ul>' +
                '<p><strong>Unique Players</strong> counts each person once, however many times they came. <strong>Sign-ins</strong> counts every entry. A player who came to two park days is one unique player and two sign-ins.</p>' +
                '<h3>Park Attendance</h3>' +
                '<p>On a park\'s attendance report, click a date in the table to open that day\'s attendance page. It lists every player who signed in that day, with their home kingdom and park, class, credits, who entered them, and an online badge. Officers with edit access to the park can fix entries there:</p>' +
                '<ul>' +
                '<li>See all players who signed in for a specific day</li>' +
                '<li>Add new attendance entries for players</li>' +
                '<li>Click the pencil to edit an entry\'s class and credits, or the <strong>X</strong> to remove it</li>' +
                '<li>Use <strong>Previous</strong> and <strong>Next</strong> to move between park days</li>' +
                '</ul>' +
                '<p>The <strong>Park Attendance Explorer</strong> lets you compare parks and periods to review trends in park activity over time (average weekly attendance, unique players and total sign-ins).</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> To check your own work after a park day, open the report for the past week, click the park day\'s date, and compare the list against your sign-in sheet.</blockquote>' +
                '<h3>Event Attendance Report</h3>' +
                '<p>The event attendance report lists events with their park, dates, location, attendance and RSVPs. Each event also has its own attendance view showing everyone who was checked in. Event managers can see the full list and add or remove entries as needed (see <a href="#help/rsvp-attendance" class="orkdoc-xref" data-doc="rsvp-attendance">RSVP &amp; Event Attendance</a>).</p>' +
                '<h3>New Player Attendance</h3>' +
                '<p>The <strong>New Player Attendance</strong> report is run for a kingdom: choose a <strong>Start Date</strong> and <strong>End Date</strong> and it counts the new players whose first sign-in falls in that range, along with how many visits they made and how many came back (2 or more visits). Parks and kingdoms use it to see how many new people are showing up and whether they stay. For where those players came from, officers can use <a href="#help/player-recruitment" class="orkdoc-xref" data-doc="player-recruitment">Player Recruitment</a>.</p>' +
                '<h3>Player Profile Attendance</h3>' +
                '<p>On any player\'s profile, the <strong>Attendance</strong> tab shows their complete personal attendance history with dates, kingdoms, parks, events, classes, credits, and who entered each one. Click a date to open that day\'s park attendance page. Officers with edit access to a park see a pencil and a trash button on that park\'s entries, which let them correct the date, class, credits and online setting, or delete an entry.</p>' +
                '<h3>Online vs. In-Person in Reports</h3>' +
                '<p>Reports treat online sign-ins in one of three ways:</p>' +
                '<ul>' +
                '<li><strong>Separate columns</strong> &mdash; The Attendance report shows <strong>In-Person</strong>, <strong>Online</strong>, and <strong>Total</strong> columns for each period. A player with both kinds of sign-in counts once in each split and once in the total.</li>' +
                '<li><strong>An In-Person / Online / All switch</strong> &mdash; The Park Attendance Explorer, New Player Attendance, State of Amtgard, and Population Explorer (as <strong>Sign-ins counted</strong>) let you choose which sign-ins to count. <strong>All</strong> is the default. Officers also get this switch in the corner of the attendance average cards on their park or kingdom page.</li>' +
                '<li><strong>Everything counted</strong> &mdash; Most other reports, such as rosters and active-player lists, count all sign-ins the same way.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Officers can use the CSV export to create custom reports or share attendance data with kingdom leadership for planning purposes.</blockquote>'
            }
          ]
        },
        {
          id: 'live-weather',
          title: 'Live & Weather',
          icon: 'fas fa-satellite-dish',
          articles: [
            {
              id: 'live-attendance',
              title: 'Live Attendance Dashboard',
              audience: 'player',
              related: ['weather', 'how-attendance-works', 'event-signin-links'],
              body:'<h2>Live Attendance Dashboard</h2>' +
                '<p>The <strong>Live Attendance</strong> dashboard shows who\'s signing in across Amtgard right now. It\'s a rolling view of the <strong>past 24 hours</strong> of sign-ins &mdash; a great way to see which parks and events are active and to feel the heartbeat of the game in real time.</p>' +
                '<p>The page shows park-level totals only. It does not list player names, so anyone can open it. When you are logged in, you will also find a <strong>Live Attendance</strong> link on the home page.</p>' +
                '<h3>The Top of the Page</h3>' +
                '<p>The header shows the number of parks and sign-ins in the past 24 hours, and a big number for players <strong>active right now</strong> (signed in during the past 3 hours).</p>' +
                '<h3>The Live Map</h3>' +
                '<p>The map plots a marker at every park and event with recent sign-ins. Rings around a marker show how recent the activity is: <strong>past 30 minutes</strong>, <strong>past 3 hours</strong> or <strong>past 24 hours</strong>, and events are marked with a calendar icon. When a new player signs in somewhere, that location\'s marker gives a quick <strong>gold flash</strong> &mdash; so you can literally watch activity light up across the map as the day goes on.</p>' +
                '<p>Click a marker, or search for a park or event in the box at the top of the side panel, to see its name, kingdom and city, and its sign-in counts for the past 24 hours, 3 hours and 30 minutes (with the weather when it is known). The <strong>&nearr;</strong> button opens that park or event in the ORK.</p>' +
                '<h3>The Live Ticker</h3>' +
                '<p>Alongside the map, a live ticker lists the most recent sign-ins as they happen, each tagged with the park or event name and the time. Sign-in times are shown in <strong>your own local timezone</strong>, so you never have to do any math to know how fresh an entry is. Online sign-ins carry an online badge.</p>' +
                '<p>When someone is signing in for the very first time, the ticker celebrates them with a <strong>&ldquo;New player&rdquo;</strong> label and a pop-up message naming the park &mdash; a nice way to spot newcomers joining the game.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The dashboard follows the time an entry was <em>saved</em> in the ORK, not the date of the park day. A sign-in that an officer enters later the same evening will show up when it is entered, and an entry for an older date typed in today will appear as new activity.</blockquote>' +
                '<h3>Staying Current</h3>' +
                '<p>The dashboard <strong>refreshes itself automatically</strong> &mdash; you don\'t need to reload the page. New sign-ins, updated counts, and marker flashes appear on their own as activity comes in. The numbers are cached for a short time, so a sign-in can take up to a minute or so to appear.</p>' +
                '<h3>Keyboard Shortcuts</h3>' +
                '<p>Press <strong>?</strong> in the header to see the list. Press <strong>/</strong> to focus the search box, use the up and down arrows to move through results and <strong>Enter</strong> to pick one. <strong>Esc</strong> closes the search and the info panel and fits the map.</p>' +
                '<h3>Troubleshooting</h3>' +
                '<ul>' +
                '<li><strong>My park isn\'t on the map.</strong> A park appears only after someone has signed in there in the past 24 hours, and the map can only place a park that has a location on file. If your park is missing from the map even after a sign-in, ask your kingdom officers to check the park\'s location.</li>' +
                '<li><strong>Our sign-ins are missing.</strong> Check that the attendance was actually saved (see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>). Attendance is counted for the park where it was entered.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Use the &ldquo;Reset view&rdquo; control (or press Esc on a desktop) to zoom the map back out and fit every active location on screen at once.</blockquote>'
            },
            {
              id: 'weather',
              title: 'Weather Forecasts & Safety',
              audience: 'player',
              related: ['live-attendance', 'park-overview', 'events-overview'],
              body:'<h2>Weather Forecasts &amp; Safety</h2>' +
                '<p>Amtgard happens outdoors, so the ORK brings weather right to where you\'re planning your day. Forecasts and safety badges appear in several places, plus there\'s a dedicated <strong>Weather</strong> page that pulls it all together.</p>' +
                '<h3>Where You\'ll See Weather</h3>' +
                '<ul>' +
                '<li><strong>Park profiles</strong> &mdash; a weather card in the stats row shows the forecast for that park\'s location</li>' +
                '<li><strong>Event detail pages</strong> &mdash; the forecast for the event\'s venue, so you know what to pack</li>' +
                '<li><strong>The Live map</strong> &mdash; current conditions surface on a park\'s info panel when you click its marker</li>' +
                '</ul>' +
                '<h3>The Weather Page</h3>' +
                '<p>The <strong>Weather</strong> page gives you the big picture. From the home page, log in and choose <strong>Weather Forecast</strong> in the <strong>Reports and Utilities</strong> list. Anyone can also open the page directly at <code>index.php?Route=Weather</code> without logging in; the home-page link only appears once you are logged in. It includes:</p>' +
                '<ul>' +
                '<li>A <strong>map</strong> of parks and their conditions</li>' +
                '<li>A <strong>date pill strip</strong> across the top &mdash; tap Today or any of the next several days to jump that date</li>' +
                '<li>A <strong>per-day play list</strong> of parks with in-person play scheduled, alongside their forecast and any safety flags</li>' +
                '<li><strong>Upcoming events</strong> with their venue forecasts, so you can plan ahead</li>' +
                '</ul>' +
                '<h3>What the Safety Badges Mean</h3>' +
                '<p>Safety badges are quick visual cues to help you decide whether (and how) to show up. They come in two flavors:</p>' +
                '<ul>' +
                '<li><strong>Warnings</strong> flag genuinely hazardous conditions no matter where you live &mdash; think extreme heat, frostbite-risk cold, thunderstorms, severe wind gusts, or very high UV. If you see one, take it seriously: hydrate, layer up, seek shade, or consider sitting the day out.</li>' +
                '<li><strong>Cautions</strong> are relative heads-up notes &mdash; a day that\'s notably warmer, cooler, or windier than the rest of the week for that location. They aren\'t dangerous on their own, just worth knowing so you can dress for it.</li>' +
                '</ul>' +
                '<p>For the curious, here is exactly what triggers each warning. Every number comes from the day\'s forecast, not from a sensor at the field:</p>' +
                '<ul>' +
                '<li><strong>Extreme heat</strong> &mdash; the forecast &ldquo;feels like&rdquo; high is 103&deg;F (about 39&deg;C) or more.</li>' +
                '<li><strong>Frostbite risk</strong> &mdash; the forecast &ldquo;feels like&rdquo; low is 0&deg;F (about &minus;18&deg;C) or less.</li>' +
                '<li><strong>Thunderstorms</strong> &mdash; the forecast calls for thunderstorms that day.</li>' +
                '<li><strong>Severe wind</strong> &mdash; forecast gusts of 40 mph (65 km/h) or more.</li>' +
                '<li><strong>Very high UV</strong> &mdash; a forecast UV index of 10 or more.</li>' +
                '<li><strong>Warm day / Cool day</strong> cautions &mdash; the &ldquo;feels like&rdquo; high is at least 10&deg;F off the average of the other days in the forecast week (and at least 75&deg;F for Warm, at most 60&deg;F for Cool). <strong>Windy day</strong> &mdash; gusts at least 15 mph above that week\'s average.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> The ORK does <strong>not</strong> detect lightning, track a storm cell, or know the heat index at the field right now. A Thunderstorms badge means storms are in the day\'s forecast, and the absence of one does not mean the sky is clear. On the day, check a live radar or lightning-alert app and follow your field\'s safety plan. Calling a hold, delaying, or ending play is a decision for the officers and marshals on site, not the ORK.</blockquote>' +
                '<h3>Tap a Badge for Safety Tips</h3>' +
                '<p>The <strong>Extreme heat</strong> and <strong>Frostbite risk</strong> badges on park, event, and weather pages can be clicked or tapped. Each opens a short safety summary with links to trusted guidance:</p>' +
                '<ul>' +
                '<li><strong>Extreme Heat Safety</strong> &mdash; links to the CDC and Health Canada, including Health Canada\'s advice on medications and heat</li>' +
                '<li><strong>Frostbite &amp; Hypothermia Safety</strong> &mdash; links to the CDC on hypothermia and Health Canada on extreme cold</li>' +
                '</ul>' +
                '<h3>&ldquo;Feels Like&rdquo; Temperatures</h3>' +
                '<p>When heat index or wind chill pushes the apparent temperature meaningfully away from the plain air reading, weather cards and map popups add it after the temperature &mdash; for example, &ldquo;(feels 107/41&deg;)&rdquo; &mdash; so the number matches the weekly rundown at the top of the Weather page.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> A badge is a planning aid, not a final ruling &mdash; always use your own judgment and follow any guidance from your park\'s officers.</blockquote>' +
                '<h3>Lightning, Storms, and Who Calls a Hold</h3>' +
                '<ul>' +
                '<li><strong>There is no separate lightning badge.</strong> Lightning falls under the <strong>Thunderstorms</strong> badge (a &#9928;&#65039; warning). It appears when the day&rsquo;s forecast includes a thunderstorm; it is a forecast, not a live strike warning.</li>' +
                '<li>The ORK does not know if a storm is near the field right now, and it does not tell anyone to stop play.</li>' +
                '<li><strong>The decision to call a hold, delay, or end play belongs to the people on site:</strong> the monarch, event staff, and the reeves or marshals running the field, following your kingdom&rsquo;s rules (see your Corpora and event safety rules) The <strong>Corpora</strong> is your kingdom&rsquo;s governing document (see the <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>). If you cannot find a rule on lightning in it, ask your monarch or Guildmaster of Reeves. The ORK does not say which role has that authority, so check with your park or kingdom officers before game day.</li>' +
                '<li>On the day, use a live radar or lightning-alert app, agree on a plan with staff before the first match, and err toward stopping early.</li>' +
                '</ul>' +
                '<h3>Checklist for Reeves and Marshals</h3>' +
                '<p>The ORK has no safety plan or hold feature, so settle these with your staff <em>before the first match</em>. Your kingdom&rsquo;s Corpora and event rules decide the answers; the ORK does not.</p>' +
                '<ol>' +
                '<li>Who on site can call a hold (monarch, event staff, a lead marshal or reeve)? Agree on one name.</li>' +
                '<li>What triggers a hold (for example lightning or thunder nearby, a heat limit you set)? Decide this ahead of time, not mid-match.</li>' +
                '<li>Which live radar or lightning-alert app will someone watch, and who is watching it?</li>' +
                '<li>How will you tell every ring to stop (horn, runner, phone call), and where do people shelter?</li>' +
                '<li>Where are water, shade and first aid, and how often are water breaks?</li>' +
                '<li>How will play restart, and who decides when it is safe?</li>' +
                '</ol>' +
                '<p>For the Reeve test and card, see <a href="#help/becoming-a-reeve" class="orkdoc-xref" data-doc="becoming-a-reeve">Becoming a Reeve</a>.</p>' +
                '<h3>Heat, Water Breaks, and Alerts</h3>' +
                '<p>The only heat threshold the ORK applies is <strong>Extreme heat</strong>: a forecast &ldquo;feels like&rdquo; high of 103&deg;F (about 39&deg;C) or more. Those numbers come from the forecast provider&rsquo;s model, not from a measurement at the field, and there is no lower &ldquo;heat advisory&rdquo; badge. Hot days below that line can still be dangerous, so plan water breaks by how it feels on the field rather than waiting for a badge.</p>' +
                '<p>The ORK does not send push notifications or emails for weather. You have to open the Weather page, or a park or event page, to see warnings. Check the morning of the game.</p>' +
                '<h3>Why Is My Park Missing or Greyed Out?</h3>' +
                '<p>The per-day play list shows parks that have in-person play scheduled that day (from the park&rsquo;s schedule). Weather is only fetched for active parks, meaning parks with attendance recorded in the last 60 days. If your park is new or quiet, make sure its schedule is entered and that its officers record attendance; once attendance is recorded the park is picked up on a later refresh. If it still shows &ldquo;no recent activity &mdash; weather not tracked&rdquo;, tell your park or kingdom officers so they can check.</p>' +
                '<h3>How Fresh Is the Forecast?</h3>' +
                '<p>Forecasts are refreshed in the background on a schedule: about every hour for a park that meets today, and about every 90 minutes for every other active park. Event venues follow the same two intervals. Current conditions are only shown while they are less than two hours old. Forecasts only reach about a week ahead, so a park or event further out will show no forecast or badges yet.</p>' +
                '<p>Weather data comes from Open-Meteo.com. Forecasts for the same day can change, so re-check before you leave.</p>' +
                '<p>Parks with no attendance recorded in the last 60 days are considered dormant. Their weather is not tracked &mdash; the Weather page map marks them &ldquo;no recent activity &mdash; weather not tracked&rdquo; &mdash; and they are left out of the rundown\'s badge counts and its worst-forecast pick.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Check the Park or Event page again the morning of a game day for the freshest read on conditions.</blockquote>'
            }
          ]
        },

        {
          id: 'tournaments',
          title: 'Tournaments',
          icon: 'fas fa-trophy',
          articles: [
            {
              id: 'tournaments-overview',
              title: 'Tournaments Overview',
              audience: 'player',
              related: ['creating-tournament', 'events-overview', 'kingdom-overview'],
              body: '<h2>Tournaments Overview</h2>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The Tournament Module is under construction. Tournaments are currently <strong>not shown</strong> on kingdom, park, or event profile pages, and the older setup pages described here are basic. The tournament tools are being rebuilt, and this article will be updated when the new version ships.</blockquote>' +
                '<p>Tournaments in the ORK are bracket-style competitions that can be associated with a <strong>kingdom</strong>, a <strong>park</strong>, or an <strong>event</strong>. They are meant to give you one place to set up divisions and record competitive play.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Do not rely on the ORK to run a live tournament today. Keep your own bracket (paper, a whiteboard, or a spreadsheet) and your own list of who has been checked as qualified to reeve. The ORK does not verify reeve or marshal qualifications for a tournament. To look up who is Reeve qualified in your kingdom or park, see <em>Checking Whether Other Reeves Are Qualified</em> in <a href="#help/award-specialty-reports" class="orkdoc-xref" data-doc="award-specialty-reports">Award &amp; Specialty Reports</a>; to become one, see <a href="#help/becoming-a-reeve" class="orkdoc-xref" data-doc="becoming-a-reeve">Becoming a Reeve</a>.</blockquote>' +
                '<h3>How Tournaments Are Structured</h3>' +
                '<p>Every tournament has three layers:</p>' +
                '<ul>' +
                '<li><strong>Tournament</strong> &mdash; The top-level record. It has a name, description, date, and an optional association with a kingdom, park, or event.</li>' +
                '<li><strong>Brackets</strong> &mdash; Divisions or categories within the tournament (for example, &ldquo;Sword &amp; Board&rdquo; or &ldquo;Florentine&rdquo;). Each bracket has its own settings for competition style and participants.</li>' +
                '<li><strong>Participants</strong> &mdash; The individual players or teams entered into a bracket.</li>' +
                '</ul>' +
                '<h3>Bracket Settings</h3>' +
                '<p>Each bracket is configured with several options:</p>' +
                '<ul>' +
                '<li><strong>Style</strong> &mdash; What is being fought or played: Single Sword, Florentine, Sword and Shield, Great Weapon, Missile, Jugging, Battlegame, Quest, or Other. A <strong>Note</strong> field lets you add detail.</li>' +
                '<li><strong>Method</strong> &mdash; The bracket format: Single Elimination, Double Elimination, Swiss, Round Robin, Ironman, or Judge\'s Score.</li>' +
                '<li><strong>Rings</strong> &mdash; The number of simultaneous competition areas (rings or fields) used for that bracket.</li>' +
                '<li><strong>Competitors</strong> &mdash; Individuals or Teams.</li>' +
                '<li><strong>Seeding</strong> &mdash; How the starting order is set (Random, Random + Manual, Manual, Performance Score, or Performance + Manual).</li>' +
                '</ul>' +
                '<h3>Style, Method and Seeding: Which Is Which?</h3>' +
                '<p>They sound alike, but each answers a different question:</p>' +
                '<ul>' +
                '<li><strong>Style</strong> answers &ldquo;what are we fighting or playing?&rdquo; (Florentine, Missile, Battlegame&hellip;). It is a label for the division.</li>' +
                '<li><strong>Method</strong> answers &ldquo;how is the bracket run?&rdquo; (single elimination, round robin&hellip;).</li>' +
                '<li><strong>Seeding</strong> answers &ldquo;who starts where?&rdquo; (random draw, or placed by hand).</li>' +
                '</ul>' +
                '<p><strong>Worked example:</strong> A Florentine division with 8 fighters, one ring, and everyone drawn out of a hat would be Style = <em>Florentine</em>, Method = <em>Single Elimination</em>, Rings = <em>1</em>, Competitors = <em>Individuals</em>, Seeding = <em>Random</em>. A Sword and Shield division where you want a loss to not knock a fighter out would use Method = <em>Double Elimination</em> instead.</p>' +
                '<p><strong>Rings</strong> is simply the number of fields you plan to run at once. In the current setup pages it is a number saved on the bracket and shown in the bracket list, so you and your helpers know the plan. It does not assign matches to rings or build a schedule.</p>' +
                '<h3>What Works Today and What Does Not</h3>' +
                '<p><strong>You can rely on:</strong></p>' +
                '<ul>' +
                '<li>Saving a tournament record (name, description, link, date) tied to a kingdom, park, or event.</li>' +
                '<li>Saving brackets under a tournament with the Style, Method, Rings, Competitors, and Seeding settings above, and seeing the list of brackets on the tournament&rsquo;s worksheet page.</li>' +
                '</ul>' +
                '<p><strong>You cannot rely on (not built on the current pages):</strong></p>' +
                '<ul>' +
                '<li>Adding competitors or registration, generating matches, recording wins, advancing winners, or undoing a result.</li>' +
                '<li>Points or scoring, a phone-friendly organizer view, printable reports, or spreadsheet exports.</li>' +
                '<li>Assigning matches to rings, or live bracket views for players.</li>' +
                '</ul>' +
                '<p>The rebuilt tournament tools have not shipped, so there is no release date to give you yet. This article will be updated when they do.</p>' +
                '<h3>Finding a Tournament From an Event</h3>' +
                '<p>There is no Tournaments tab on event, park, or kingdom profile pages, and no bracket view on game day. A tournament is only linked to an event when it was created from that event&rsquo;s context, and the older worksheet page is the only place it can be opened. If your event has a tournament, ask the person who set it up for its link, and plan to run the actual bracket on paper or a spreadsheet. To add a tournament to your event, see <a href="#help/creating-tournament" class="orkdoc-xref" data-doc="creating-tournament">Creating a Tournament</a>.</p>' +
                '<h3>Officials and Reeves</h3>' +
                '<p>The ORK does not track who is reeving or judging a tournament, and it has no place to assign reeves, judges, or marshals to a bracket or ring. It also does not check anyone&rsquo;s qualifications. Keep that list yourself (paper or a spreadsheet) and follow your kingdom&rsquo;s own process for who may reeve. The <strong>Reeve Qualified</strong> report (see <a href="#help/award-specialty-reports" class="orkdoc-xref" data-doc="award-specialty-reports">Award &amp; Specialty Reports</a>) lists who currently holds the qualification.</p>'
            },
            {
              id: 'creating-tournament',
              officer: true,
              title: 'Creating a Tournament',
              audience: 'officer',
              related: ['tournaments-overview', 'creating-events', 'permissions'],
              body: '<h2>Creating a Tournament</h2>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The tournament tools are being rebuilt. The pages below are the older setup pages: there is no <strong>Tournaments</strong> tab or button on kingdom, park, or event profiles right now, and the setup pages cannot yet add competitors, run matches, or record results. See <a href="#help/tournaments-overview" class="orkdoc-xref" data-doc="tournaments-overview">Tournaments Overview</a>.</blockquote>' +
                '<p>You need to be logged in. Adding brackets requires edit-level authorization for the tournament\'s kingdom, park, or event (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions</a>). Here is the workflow the setup pages support:</p>' +
                '<ol>' +
                '<li><strong>Create the Tournament</strong> &mdash; fill in its name, description, and date.</li>' +
                '<li><strong>Add Brackets</strong> &mdash; one per division, each with its own format.</li>' +
                '</ol>' +
                '<h3>Step 1: Create the Tournament</h3>' +
                '<p>On the <strong>Create Tournament</strong> form, fill in the basic details, then press <strong>Create Tournament</strong>. The tournament is tied to the kingdom, park, or event you came from, so start from that context rather than a bare page. Existing tournaments for that context are listed above the form.</p>' +
                '<ul>' +
                '<li><strong>Name</strong> (required) &mdash; A descriptive title for the tournament.</li>' +
                '<li><strong>Description</strong> &mdash; Additional details such as rules or format notes.</li>' +
                '<li><strong>When</strong> &mdash; Use the date picker to set the tournament date.</li>' +
                '</ul>' +
                '<h3>Step 2: Add Brackets</h3>' +
                '<p>Open the tournament (from the list on the Create Tournament page) to reach the bracket worksheet. In <strong>Add Bracket</strong>, configure:</p>' +
                '<ul>' +
                '<li><strong>Style</strong> &mdash; Single Sword, Florentine, Sword and Shield, Great Weapon, Missile, Other, Jugging, Battlegame, or Quest, plus an optional <strong>Note</strong>.</li>' +
                '<li><strong>Method</strong> &mdash; Single Elimination, Double Elimination, Swiss, Round Robin, Ironman, or Judge\'s Score.</li>' +
                '<li><strong>Rings</strong> &mdash; How many fields or rings will run simultaneously.</li>' +
                '<li><strong>Competitors</strong> &mdash; Individuals or Teams.</li>' +
                '<li><strong>Seeding</strong> &mdash; Random, Manual, or a performance-based option.</li>' +
                '</ul>' +
                '<p>Press <strong>Add Bracket</strong> to save it.</p>' +
                '<h3>What Is Not Available Yet</h3>' +
                '<ul>' +
                '<li>Adding competitors to a bracket, copying a bracket, and editing or deleting a tournament are not available on the current setup pages.</li>' +
                '<li>There is no match generation, result or points entry, mobile organizer, report, or spreadsheet export on these pages.</li>' +
                '</ul>' +
                '<h3>Connecting a Tournament to Your Event</h3>' +
                '<p><strong>Short answer:</strong> there is no button for this on the event page. The one working route is to open the Create Tournament page with your event&rsquo;s date ID in the address.</p>' +
                '<ol>' +
                '<li>Log in, then open your event&rsquo;s date page. Its address ends in <code>Event/detail/EVENTID/DETAILID</code>; note the second number (DETAILID). For example, if the address ends in <code>Event/detail/123/456</code>, then 123 is the event and <strong>456</strong> is your DETAILID. On a phone the address bar may show only the site name until you tap it; this is much easier on a laptop.</li>' +
                '<li>In the address bar, go to <code>index.php?Route=Tournament/create&amp;EventCalendarDetailId=DETAILID</code>, using your own number.</li>' +
                '<li>Fill in <strong>Name</strong>, <strong>Description</strong> and <strong>When</strong>, then press <strong>Create Tournament</strong>. It is saved against that event.</li>' +
                '</ol>' +
                '<p>Even after this, the tournament will not appear on the event page; open it from the list on the Create Tournament page. Treat this as a planning record only.</p>' +
                '<p>A tournament is connected to an event when the Create Tournament page is opened for that event; the event is passed along with the page address and saved with the tournament. The older Admin Panel pages carry a <strong>Create Tournament</strong> link for kingdoms and parks, but the current event pages have no tournament button or tab. If you cannot find the link for your event, ask your kingdom or park officers, and treat the tournament record as optional until the rebuilt tools ship.</p>' +
                '<h3>Who Can Do What</h3>' +
                '<ul>' +
                '<li><strong>Create a tournament record:</strong> any logged-in player can save one; the page does not check an office.</li>' +
                '<li><strong>Add brackets:</strong> you need edit-level authority over the tournament&rsquo;s kingdom, park, or event (for example, a park or kingdom officer with that authority, or someone granted edit access to the event). See <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions</a>.</li>' +
                '<li><strong>View:</strong> the worksheet pages have no per-person view restriction beyond the site itself.</li>' +
                '<li><strong>Helpers:</strong> there is no &ldquo;add a helper to this tournament&rdquo; feature. Anyone with the edit authority above can add brackets; nobody else can be added to a single tournament.</li>' +
                '</ul>' +
                '<h3>Running a Bracket on Game Day</h3>' +
                '<p>There is no bracket sheet to download from the ORK. A plain sheet you can copy by hand or into a spreadsheet:</p>' +
                '<ul>' +
                '<li><strong>Header:</strong> event, division (style), ring, reeve, date.</li>' +
                '<li><strong>Entrants:</strong> one numbered row each (seed #, persona name, ORK player name).</li>' +
                '<li><strong>Matches:</strong> one row each with Round, Match #, Fighter A, Fighter B, Winner, Score or points, Ring, Time.</li>' +
                '<li><strong>Double elimination:</strong> keep a separate Losers Bracket block, with a final row for a possible reset match.</li>' +
                '<li><strong>Corrections:</strong> cross out and initial; do not erase.</li>' +
                '</ul>' +
                '<p>The ORK cannot run the bracket for you today: it has no match entry, winner advancement, undo, or phone organizer. On the field, keep the bracket on a printed sheet, whiteboard, or spreadsheet, correct mistakes there, and share the results through your usual park or kingdom channels afterward. The setup pages above are only for recording the plan.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Until the rebuilt tournament tools ship, run your bracket on paper or a spreadsheet and share the results through your usual park or kingdom channels.</blockquote>'
            }
          ]
        },
        {
          id: 'units',
          title: 'Companies & Households',
          icon: 'fas fa-shield-alt',
          articles: [
            {
              id: 'understanding-units',
              title: 'Understanding Units',
              audience: 'player',
              related: ['managing-units', 'heraldry', 'viewing-profile'],
              body:'<h2>Understanding Units</h2>' +
                '<p>Units are player-created groups that exist independently of the park and kingdom structure. They represent fighting companies and households.</p>' +
                '<h3>Why make a unit?</h3>' +
                '<p>&ldquo;Unit&rdquo; is just the ORK&rsquo;s word for a named group of players. Making one gives your group its own page (with a description, history, website link and heraldry), a roster, and a listing: it appears on the member&rsquo;s profile and on the <strong>Companies &amp; Households</strong> list for the park or kingdom pages (follow the <strong>Companies &amp; Households</strong> link in the Quick Links area of a park or kingdom page). It is a way to show who belongs to your group and to find each other; it does not change attendance, awards or park membership. In practice a unit is useful for keeping a roster of your fighting company or household in one place, letting newcomers and visitors find you from the park or kingdom listing, and giving the group a shared name and banner. Units are not tied to events or awards in the ORK (the unit page does not issue awards or sign people in), so use the park or event for those.</p>' +
                '<h3>Company or Household?</h3>' +
                '<p>The type is mostly a label. A <strong>Company</strong> is meant for a fighting group and its leader starts as <strong>Captain</strong>; a <strong>Household</strong> is meant for a social group or family and its leader starts as <strong>Lord</strong>. Both have the same page, roster, heraldry and management tools, and the permissions are identical. Nothing you can see or do differs between the two, apart from the starting title (Captain or Lord). You will see the unit on your Companies &amp; Households card only while you are an active member. Choose Company if you mostly think of the group as a fighting team, Household if it is more of a social group. You can change your mind later: a manager can <strong>Convert</strong> the type (see <a href="#help/managing-units" class="orkdoc-xref" data-doc="managing-units">Managing Units</a>).</p>' +
                '<p>No kingdom approval is needed and the ORK does not enforce a minimum number of members: a unit is created as soon as you confirm. Unit pages and lists are meant to be seen by other players, so pick a name and description you are happy to have public.</p>' +
                '<h3>Types of Units</h3>' +
                '<ul>' +
                '<li><strong>Company</strong> &mdash; A fighting group, such as a battle company. When you create a company, you automatically become its <strong>Captain</strong> and its manager.</li>' +
                '<li><strong>Household</strong> &mdash; A social group or family structure. The creator becomes the <strong>Lord</strong> of the household and its manager.</li>' +
                '<li><strong>Event</strong> &mdash; A staff group for running an event, whose leader has the <strong>Organizer</strong> role. You may see these on unit lists, but you will not normally create one yourself; the <strong>Create</strong> button on your profile only offers Company and Household.</li>' +
                '</ul>' +
                '<h3>Unit Information</h3>' +
                '<p>Each unit has a profile page displaying:</p>' +
                '<ul>' +
                '<li><strong>Name</strong> &mdash; The unit&rsquo;s display name.</li>' +
                '<li><strong>Type</strong> &mdash; Company or Household.</li>' +
                '<li><strong>Description</strong> &mdash; A summary of the unit&rsquo;s purpose or theme.</li>' +
                '<li><strong>History</strong> &mdash; Background and lore for the unit.</li>' +
                '<li><strong>URL</strong> &mdash; An optional link to the unit&rsquo;s website or social media.</li>' +
                '<li><strong>Heraldry</strong> &mdash; An uploaded image representing the unit&rsquo;s arms or logo. See <a href="#help/heraldry" class="orkdoc-xref" data-doc="heraldry">Heraldry</a> for the upload steps and the unit image size limit.</li>' +
                '<li><strong>Banner</strong> &mdash; An optional wide picture across the top of the unit page.</li>' +
                '<li><strong>Members</strong> and <strong>Active (12 mo)</strong> &mdash; the number of people on the roster, and how many of them have signed in within the past year.</li>' +
                '</ul>' +
                '<p>The roster lists each member&rsquo;s persona, park, kingdom, role, title, and last sign-in. You can find units on the <strong>Units</strong> list, which can be filtered to Companies or Households.</p>' +
                '<h3>Membership</h3>' +
                '<p>Unit members each have a <strong>role</strong> (Member, Captain, Lord, or Organizer) and an optional <strong>title</strong> (for example, &ldquo;Founder&rdquo;). Members are active or retired. Units are separate from your park and kingdom membership &mdash; you can belong to a unit regardless of which park or kingdom you play in, and you can belong to more than one.</p>' +
                '<h3>Where you see your units</h3>' +
                '<p>Your profile has a <strong>Companies &amp; Households</strong> card listing every unit you are an active member of, with its type. Click a name to open the unit page. If a unit shows up there and you do not know why, a manager of that unit added you; ask them, or use the <strong>&times;</strong> next to the unit to leave it. Adding a member is all it takes: the unit appears on that player&rsquo;s profile automatically, so a leader with five members does nothing extra for each of them. Once you are retired from a unit it disappears from the card. There is no setting to hide a unit while you are an active member, other than leaving it. Every unit you belong to is treated the same way on the card.</p>' +
                '<p>Nobody is notified or asked for consent when a manager adds them (the ORK has no confirmation or notification step for it), so tell your friends before you add them. They can always leave themselves, as below.</p>' +
                '<h3>Joining and leaving</h3>' +
                '<p>You cannot join a unit on your own. A manager of the unit adds you, so ask them. To leave, click the <strong>&times;</strong> beside the unit in your <strong>Companies &amp; Households</strong> card and answer <strong>Yes</strong> to <strong>Leave?</strong>. That marks you retired from the unit; a manager can add you back later.</p>' +
                '<h3>Role versus manager</h3>' +
                '<p>A member&rsquo;s <strong>role</strong> is a label shown on the roster. Being a manager is separate: managers are the people who can edit the unit and its roster. The person who creates a unit is its first manager. A Captain or Lord is not automatically a manager unless they were made one.</p>' +
                '<h3>What a unit is not</h3>' +
                '<ul>' +
                '<li>It is not a <strong>park</strong> or <strong>kingdom</strong>. Your attendance, park membership, and officers do not change when you join a unit.</li>' +
                '<li>It is not an <strong>award</strong> or a title. Belonging to a unit does not grant you anything, and the unit does not appear in your awards list.</li>' +
                '<li>It is not a place to sign in. Attendance is always recorded at a park or event.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A unit that has been <strong>retired</strong> is hidden from unit lists and search. If a unit you expected is missing, it may have been retired; ask a monarch of your kingdom. See <a href="#help/managing-units" class="orkdoc-xref" data-doc="managing-units">Managing Units</a>.</blockquote>'
            },
            {
              id: 'managing-units',
              title: 'Managing Units',
              audience: 'player',
              related: ['understanding-units', 'permissions', 'player-merge'],
              body: '<h2>Managing Units</h2>' +
                '<p>This guide is for people who run a unit. Players who only want to understand units should read <a href="#help/understanding-units" class="orkdoc-xref" data-doc="understanding-units">Understanding Units</a>.</p>' +
                '<h3>Finding your way around</h3>' +
                '<p>You do not need to be an officer to run a unit. You do not need to find a separate admin panel (an older admin page exists behind the scenes, but nothing in the menus links to it): every management control is on the unit&rsquo;s own page and is only visible to you when you are a manager (for example <strong>Edit Details</strong>, <strong>Add Member</strong>, the Managers card and the <strong>Retire</strong> card). To reach a unit page, open it from the <strong>Companies &amp; Households</strong> card on your profile, or from the <strong>Companies &amp; Households</strong> link in the Quick Links of a park or kingdom page. To <em>create</em> one, use the <strong>+</strong> button on your own profile&rsquo;s <strong>Companies &amp; Households</strong> card (steps below).</p>' +
                '<h3>Roles at a glance</h3>' +
                '<table><thead><tr><th>Role</th><th>Intended use</th><th>Gives edit rights?</th></tr></thead><tbody>' +
                '<tr><td>Member</td><td>An ordinary member.</td><td>No</td></tr>' +
                '<tr><td>Captain</td><td>Leader of a Company (what the creator of a Company starts as).</td><td>No, unless also made a manager</td></tr>' +
                '<tr><td>Lord</td><td>Leader of a Household (what the creator of a Household starts as).</td><td>No, unless also made a manager</td></tr>' +
                '<tr><td>Organizer</td><td>Leader of an event staff unit.</td><td>No, unless also made a manager</td></tr>' +
                '</tbody></table>' +
                '<p>These four are the only roles in the Add Member list. Roles are labels, plus one small power: a Captain, Lord or Organizer can claim an unmanaged unit (see below). To let a friend edit the unit, add them under <strong>Managers</strong>, not just by giving them a role. The <strong>Title</strong> (for example &ldquo;Founder&rdquo; or &ldquo;Quartermaster&rdquo;) is free text. There is no limit on how many members hold the Captain role, and you can have several managers.</p>' +
                '<h3>Who can do what</h3>' +
                '<p>Each unit has one or more <strong>managers</strong>. Managers can edit the unit&rsquo;s details, heraldry, and roster, add or remove other managers, and retire the unit. The person who creates a unit is its first manager. A member&rsquo;s <strong>role</strong> (Captain, Lord, and so on) is only a label; it does not by itself give management rights.</p>' +
                '<p>Monarchy and park officers can step in for some actions without being on the unit. Adding a member and converting the type work for officers of your own kingdom, and retiring or restoring a unit works for officers of the kingdom or park the unit&rsquo;s members play in.</p>' +
                '<h3>Creating a Unit</h3>' +
                '<p>Any logged-in player can create a unit from their own profile:</p>' +
                '<ol>' +
                '<li>Open your profile and find the <strong>Companies &amp; Households</strong> card.</li>' +
                '<li>Click the <strong>+</strong> button in the card header.</li>' +
                '<li><strong>Name</strong> &mdash; give the unit its display name (required).</li>' +
                '<li><strong>Type</strong> &mdash; choose Household or Company.</li>' +
                '<li><strong>Website URL</strong> &mdash; optional. It must start with <code>http://</code> or <code>https://</code>.</li>' +
                '<li>Click <strong>Create</strong>, then confirm with <strong>Yes, Create It</strong>.</li>' +
                '</ol>' +
                '<p>You are added as the first member with the title &ldquo;Founder&rdquo; (role Captain for a Company, Lord for a Household) and become the unit&rsquo;s manager. If you picked the wrong type, you can fix it later (see <strong>Converting Unit Type</strong> below). No kingdom approval is needed. Description, history, and heraldry are added afterward with <strong>Edit Details</strong> and the camera button on the unit page.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Search the <strong>Units</strong> list before you create a unit. Duplicates are common when a unit&rsquo;s old page has no manager or has been retired. An officer can merge duplicates (see below).</blockquote>' +
                '<h3>Editing Unit Details</h3>' +
                '<p>On the unit page, click <strong>Edit Details</strong> to change the <strong>Name</strong>, <strong>Website URL</strong>, description, and history. Description and history accept Markdown; use the <strong>?</strong> button beside each field for a cheat sheet. The <strong>Save</strong> button turns on once you change something.</p>' +
                '<h3>Heraldry and banner</h3>' +
                '<p>Click the camera button on the unit&rsquo;s logo to open <strong>Update Heraldry</strong>, then upload an image or remove the current one. Managers also get an <strong>Add Banner Image</strong> (or <strong>Update Banner Image</strong>) button on the top of the page. In the banner window you can choose <strong>Show Unit Heraldry on Left</strong> and <strong>Apply Vignette Effect</strong>, and adjust the framing. On phones the banner is cropped to its middle third, so keep the important part centered.</p>' +
                '<h3>Managing Members</h3>' +
                '<ul>' +
                '<li><strong>Add a member</strong> &mdash; Click <strong>Add Member</strong>. Search for the player, then choose a <strong>Role</strong> (Member, Captain, Lord, or Organizer) and an optional <strong>Title</strong>. This search deliberately looks at <strong>all players in every kingdom</strong>, because units cross park and kingdom lines. Use <strong>Filter players by</strong> to narrow to a kingdom or park, or type a prefix such as <code>GP: name</code> to narrow to a park. Since many players share personas, check the park and kingdom shown before you pick. The player is added right away: they are not asked to agree and are not sent a notification, so let them know. They can leave on their own from the <strong>Companies &amp; Households</strong> card on their profile.</li>' +
                '<li><strong>Edit a member</strong> &mdash; Change a member&rsquo;s role or title.</li>' +
                '<li><strong>Retire a member</strong> &mdash; Marks the member as retired and hides them from the roster. It also removes their management rights for the unit. Members can retire themselves from their own profile. Adding a retired member again brings them back.</li>' +
                '<li><strong>Remove a member</strong> &mdash; Permanently deletes the membership record and any management rights. Prefer retiring unless you added the wrong person.</li>' +
                '<li><strong>What this does to the player</strong> &mdash; Retiring or removing a member only changes their link to this unit. Their awards, attendance, park and kingdom membership and the rest of their record are untouched. A retired member no longer appears on the unit&rsquo;s roster or in the <strong>Companies &amp; Households</strong> card on their profile.</li>' +
                '</ul>' +
                '<p>A player who is already an active member cannot be added twice. Suspended players appear highlighted on the roster.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A Legend (a player marked In Memoriam) stays on a unit roster as a marked name. They cannot be retired or removed, and a Legend cannot be added to a unit.</blockquote>' +
                '<h3>Managers</h3>' +
                '<p>The <strong>Managers</strong> card lists everyone who can manage the unit. Use its edit button to open <strong>Add Manager</strong>: pick a current member from the quick list, or search for any player. A new manager is also added to the roster as a Member if they are not already on it. Use the remove button beside a manager and confirm with <strong>Remove</strong> to take their rights away; they stay on the roster.</p>' +
                '<h3>Handing off leadership</h3>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The handoff window is the same one used for retiring, but it does <em>not</em> retire anything unless you use the separate retire button below the line that says &ldquo;or retire&rdquo;. The window asks &ldquo;Are you sure you want to retire&hellip;? You can alternatively transfer ownership to another member.&rdquo; &mdash; if you only want to hand off, ignore the retire question. The only button you press is <strong>Transfer Ownership</strong>; close the window with the &times; if you change your mind.</blockquote>' +
                '<p><strong>Checklist, in this order:</strong></p>' +
                '<ol>' +
                '<li>First, finish any role edits on the roster (the new leader&rsquo;s role, and optionally your own). Once you transfer ownership you lose your edit rights, so do these first.</li>' +
                '<li>Open the <strong>Retire</strong> card on the unit page and click <strong>Retire This Unit</strong>. <em>This only opens the window; you will not retire the unit.</em> (The card is shown to managers, officers, and a sole remaining member.)</li>' +
                '<li>In the box that opens, use <strong>Transfer ownership to</strong> and pick a current member.</li>' +
                '<li>Click <strong>Transfer Ownership</strong>. The unit stays active.</li>' +
                '</ol>' +
                '<p>Want to share leadership instead of handing it over? Skip all of this and use <strong>Add Manager</strong> in the Managers card; you keep your rights.</p>' +
                '<p>The chosen member becomes a manager (and is added to the roster if needed), and <strong>you lose your own manager rights</strong>. You stay on the roster. If you only want to share the load, add them with <strong>Add Manager</strong> instead and keep your rights.</p>' +
                '<p>Transferring ownership changes who can <em>manage</em> the unit; it does not rename anyone&rsquo;s role. If you also want the new leader to be Captain or Lord, edit their role (and yours) on the roster. If you have already left and nobody is managing the unit, see <strong>When a unit has no manager</strong> below.</p>' +
                '<p>Role edits for the role labels: make the new leader Captain (Company) or Lord (Household), and optionally set your own role to Member (your title, such as &ldquo;Founder&rdquo;, can stay). Several people can be Captain at once and the ORK does not require anyone to hold the role, so you do not have to change your own.</p>' +
                '<h3>Example: a six-person company</h3>' +
                '<ul>' +
                '<li><strong>You</strong> &mdash; Captain, title &ldquo;Founder&rdquo;, manager.</li>' +
                '<li><strong>Your second-in-command</strong> &mdash; Captain, title &ldquo;Lieutenant&rdquo;, and also added under <strong>Managers</strong> so they can edit the roster and take over if you are away.</li>' +
                '<li><strong>The four fighters</strong> &mdash; Member, with an optional title such as &ldquo;Archer&rdquo;. They do not need management rights.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Add at least two managers. If the only manager leaves or goes inactive, nobody can fix the roster.</blockquote>' +
                '<h3>When a unit has no manager</h3>' +
                '<p>If every manager has left, the unit page shows an <strong>Unmanaged</strong> card. A member whose role is Captain, Lord, or Organizer sees a <strong>Claim</strong> button and can take over management of the unit by themselves. Anyone else should ask a monarch. A monarch or park officer of your own kingdom can use <strong>Add Manager</strong> on an unmanaged unit. Be sure the person asking has a legitimate reason.</p>' +
                '<h3>Converting Unit Type</h3>' +
                '<p>A Company can become a Household and the other way around. Open <strong>Edit Details</strong> and click <strong>Convert to Household</strong> (or <strong>Convert to Company</strong>). A manager of the unit or an officer of your kingdom can do this. Members, titles, and history stay as they are. Existing member roles are not renamed, so a former Captain stays a Captain on a Household until you edit them.</p>' +
                '<h3>Retiring and restoring a unit</h3>' +
                '<p>When a unit has disbanded, retire it: open the <strong>Retire</strong> card and choose <strong>Retire This Unit</strong>. A retired unit is hidden from unit lists and searches, but it is not deleted, and its roster is kept. The lists have an <strong>Include Inactive/Retired</strong> filter to show it again.</p>' +
                '<p><strong>Can a unit be deleted?</strong> Not by a manager. Retiring is the way to disband a unit. The only thing that deletes a unit is the merge tool below, which folds a duplicate into another unit. If you believe a unit must be removed entirely, ask a monarch or an ORK administrator.</p>' +
                '<p>A manager, an officer of the unit&rsquo;s kingdom or park, or the only remaining member can retire a unit. Only an <strong>officer (monarchy)</strong> can bring it back: open the retired unit&rsquo;s page and click <strong>Reactivate This Company</strong> (or <strong>Household</strong>).</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Once you retire a unit, a manager cannot reactivate it. Only monarchy can. If you only need a different person in charge, do not retire; follow <strong>Handing off leadership</strong> above and press <strong>Transfer Ownership</strong>.</blockquote>' +
                '<h3>Merging Units</h3>' +
                '<p>If the same group was created twice, an administrator or officer with management rights over <strong>both</strong> units can merge them from the <strong>Merge Units</strong> admin tool:</p>' +
                '<ol>' +
                '<li><strong>Merge Units</strong> &mdash; open the tool.</li>' +
                '<li><strong>From Unit</strong> &mdash; type a name and pick the unit that will be folded in and deleted.</li>' +
                '<li><strong>To Unit</strong> &mdash; pick the unit that will remain.</li>' +
                '<li>Click <strong>Merge Unit</strong>.</li>' +
                '</ol>' +
                '<p>Members, authorizations, awards, event records, and participants from the source move to the destination, and the source unit is deleted. The merge is recorded in the audit log.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Merging units is permanent and cannot be undone. Double-check the source and destination before confirming.</blockquote>'
            }
          ]
        },
        {
          id: 'surveys',
          title: 'Surveys',
          icon: 'fas fa-poll',
          articles: [
            {
              id: 'surveys-answering',
              title: 'Answering Surveys',
              audience: 'player',
              since: '3.5.7',
              related: ['bonus-credits', 'surveys-running', 'amtgard-classes'],
              body:'<h2>Answering Surveys</h2>' +
                '<p>Amtgard, a kingdom, or a park can ask its players questions with a survey built right in the ORK. Surveys work on a phone, and you answer them while logged in, so you are never asked to type your kingdom or how long you have played.</p>' +
                '<h3>Finding Your Surveys</h3>' +
                '<ul>' +
                '<li><strong>Site banner</strong> &mdash; A new survey can promote itself with a banner across the top of the site. Click <strong>Take survey</strong> (or <strong>Continue</strong> if you have started it), or close the banner with the &times; button.</li>' +
                '<li><strong>My Amtgard</strong> &mdash; When a survey is open to you, an alert on your My Amtgard tab invites you to take it, and the <strong>Available Surveys</strong> card at the foot of the sidebar lists every open survey you can answer.</li>' +
                '<li><strong>Kingdom and park pages</strong> &mdash; The same <strong>Available Surveys</strong> card appears on your kingdom and park pages for that kingdom&rsquo;s or park&rsquo;s surveys.</li>' +
                '<li><strong>Share links</strong> &mdash; Officers can post a survey&rsquo;s link in Discord, Facebook, or anywhere else. If you open it while logged out, you see the survey&rsquo;s title, who it is for, any bonus credit, and the closing date, with a button to log in.</li>' +
                '</ul>' +
                '<p>Each survey in the card shows who it is for, when it closes, and an <strong>Earns a bonus credit</strong> tag when answering it can earn you a credit toward your class levels. The button reads <strong>Take survey</strong>, <strong>Continue</strong> for one you have started, or <strong>Update my answers</strong> for one you can still change.</p>' +
                '<h3>Who Can Answer</h3>' +
                '<p>A park survey is for the park&rsquo;s members, a kingdom survey is for the kingdom and its principalities, and an Amtgard-wide survey can reach every kingdom or just some. The survey&rsquo;s officers may narrow it further, for example to players who attended a particular event (visitors included) or who have signed in recently. If a survey is not open to you, it tells you who it is for instead of showing an error.</p>' +
                '<h3>The Choice at the End</h3>' +
                '<p>Most surveys end with a screen titled <strong>Help us understand these results</strong>, where you choose what the ORK may attach to your answers. Your answers are recorded either way:</p>' +
                '<ul>' +
                '<li><strong>Any ORK Data</strong> &mdash; Your answers are linked to your ORK profile. The officers and ORK administrators who run the survey, now and in future reigns, will see your name beside your answers, including in exported spreadsheets.</li>' +
                '<li><strong>My Kingdom and How Long I&rsquo;ve Been Playing</strong> &mdash; Only your kingdom and a years-played range (such as 3&ndash;5 years) are recorded. No name, no profile link.</li>' +
                '<li><strong>Anonymous Only</strong> &mdash; Nothing about you is recorded.</li>' +
                '</ul>' +
                '<p>The wording of this screen is the same on every survey and survey authors cannot change it. The first screen of the survey tells you the choice is coming, so you know before you answer anything sensitive. Results never break out a group of fewer than five people, so nobody can be picked out of a small park.</p>' +
                '<table><thead><tr><th></th><th>Any ORK Data</th><th>My Kingdom and How Long I\'ve Been Playing</th><th>Anonymous Only</th></tr></thead><tbody>' +
                '<tr><td>Your name and profile</td><td>Yes</td><td>No</td><td>No</td></tr>' +
                '<tr><td>Your kingdom</td><td>Yes</td><td>Yes</td><td>No</td></tr>' +
                '<tr><td>How long you have played</td><td>Exact years</td><td>A range (Under 1 year, 1-2, 3-5, 6-10, or Over 10 years)</td><td>No</td></tr>' +
                '<tr><td>When you submitted</td><td>Date and time</td><td>Date only</td><td>Date only</td></tr>' +
                '</tbody></table>' +
                '<p>Only the officers and ORK administrators who run the survey ever see responses, and never other players. Even the kingdom-and-years choice is hidden in the results unless at least five people share it. If a survey lets you change your answers later, the Anonymous Only line adds that a private link is kept so you can come back, and it is wiped when the survey closes.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A bonus credit can only be given when you choose <strong>Any ORK Data</strong>, because the other choices leave no profile to attach it to. The last screen tells you when a survey gives a bonus credit, or may give one later. If you chose Any ORK Data before a survey said anything about credits, you will not receive one afterward. See <a href="#help/bonus-credits" class="orkdoc-xref" data-doc="bonus-credits">Bonus Credits</a>.</blockquote>' +
                '<h3>One Response Each</h3>' +
                '<p>You can answer each survey once. If you leave partway through, you can come back and <strong>Continue</strong> while it is open. After you finish, the ORK only remembers that you finished, with no date and no link to your answers, so it can stop you answering twice.</p>' +
                '<h3>Updating Your Answers</h3>' +
                '<p>Some surveys let you change your answers until they close. Your thank-you screen also gives you a link you can keep for coming back later.</p>' +
                '<ol>' +
                '<li><strong>Update my answers</strong> &mdash; after you have answered, click it on the survey&rsquo;s card. Opening the survey brings back your own answers.</li>' +
                '<li>Change whatever you like.</li>' +
                '<li><strong>Update my answers</strong> &mdash; press it at the end to save your changes.</li>' +
                '</ol>' +
                '<ul>' +
                '<li>An update replaces your earlier answers. It is still one response, and it never earns a second bonus credit.</li>' +
                '<li>You are not asked the choice at the end again; the choice you made the first time stays.</li>' +
                '<li>Once the survey closes, your answers are final.</li>' +
                '</ul>'
            },
            {
              id: 'surveys-building',
              officer: true,
              title: 'Building a Survey',
              audience: 'officer',
              since: '3.5.7',
              related: ['surveys-running', 'surveys-results', 'bonus-credits-managing', 'surveys-answering'],
              body:'<h2>Building a Survey</h2>' +
                '<p>Kingdom and park officers can build surveys for their players, and ORK administrators can run Amtgard-wide surveys.</p>' +
                '<h3>Who Can Create and Manage Surveys</h3>' +
                '<ul>' +
                '<li><strong>Kingdom officers</strong> with create or admin authority &mdash; surveys for the kingdom and its principalities, and every park survey in the kingdom</li>' +
                '<li><strong>Park officers</strong> with create or admin authority &mdash; surveys for their park</li>' +
                '<li><strong>ORK administrators</strong> &mdash; surveys at any level, including Amtgard-wide</li>' +
                '</ul>' +
                '<p>Officers with edit-only authority cannot create or manage surveys. Management stays with the office, so whoever holds it in future reigns can manage the same surveys.</p>' +
                '<h3>Will I See Manage Surveys?</h3>' +
                '<p>Short answer: <strong>if you are seated as Monarch, Regent or Prime Minister</strong> of your kingdom or park, yes. Those three offices all carry Create access at that kingdom or park, and Create is what shows <strong>Manage Surveys</strong>. Champion and Guildmaster of Reeves (GMR) are titles only and carry no access. Other offices, such as a Chancellor, are not part of that list: they see Manage Surveys only if someone has also given them Create by hand. See the office table in <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The access only comes with the office once someone with the right access has seated you in the ORK; being elected in person does nothing on its own. The Prime Minister has the same Create access as the Monarch, so the ORK will show a PM the same survey tools. Any split of duties is your court\'s own custom.</blockquote>' +
                '<p>To check for yourself:</p>' +
                '<ol>' +
                '<li>Open your kingdom or park page and look for the <strong>Admin Tasks</strong> tab. If you do not see it, you have no admin authority there.</li>' +
                '<li>In <strong>Admin Tasks</strong>, look for <strong>Manage Surveys</strong> under <strong>Surveys</strong>. If it is there, you can build and manage surveys.</li>' +
                '<li>Still unsure? Open <strong>Roles &amp; Permissions</strong> in the admin menu: an office that carries access shows you marked "via officer". If you are not listed, ask your Monarch or an ORK administrator. Edit-only access is not enough to build surveys.</li>' +
                '</ol>' +
                '<h3>Where to Find Surveys</h3>' +
                '<ol>' +
                '<li><strong>Admin Tasks</strong> &mdash; open that tab on your kingdom or park page. (ORK administrators find <strong>Surveys</strong> in the Admin panel instead.)</li>' +
                '<li><strong>Manage Surveys</strong> &mdash; click it under <strong>Surveys</strong>.</li>' +
                '<li><strong>New Survey</strong> &mdash; click it to start. A new survey begins as a <strong>Draft</strong>, which players cannot see until you open it.</li>' +
                '</ol>' +
                '<p>The Surveys list is organized by level (Amtgard, Kingdom, and Park) and shows surveys from other levels that reach your players alongside your own, with fewer actions on the ones you do not own. Row actions include <strong>Build</strong>, <strong>Preview</strong>, <strong>Take</strong>, <strong>Results</strong>, <strong>Clone</strong>, <strong>Share Link</strong>, <strong>Credits</strong>, <strong>Archive</strong>, and <strong>Delete</strong>, depending on the survey and your access.</p>' +
                '<h3>The Builder</h3>' +
                '<ul>' +
                '<li><strong>The canvas</strong> shows your pages the way a player will see them. Click a question to edit it in place: type the question, click an option to rename it, and use the question&rsquo;s toolbar to change its type, make it required, duplicate it, or delete it. The &hellip; menu holds skip logic, shuffling, and answer limits.</li>' +
                '<li><strong>Survey settings</strong> are collapsible sections: <strong>Basics</strong>, <strong>Screens</strong> (welcome and thank-you), <strong>Audience</strong>, <strong>Schedule</strong>, <strong>Privacy</strong>, <strong>Promotion</strong>, and <strong>Experience</strong>.</li>' +
                '</ul>' +
                '<p>Everything saves as you go. The status in the header reads <strong>Saved</strong> once your changes are stored.</p>' +
                '<h3>Question Types</h3>' +
                '<ul>' +
                '<li><strong>Multiple choice, Dropdown, Yes / No</strong> &mdash; one pick from a list</li>' +
                '<li><strong>Checkboxes</strong> &mdash; several picks, with an optional minimum and maximum</li>' +
                '<li><strong>Rating</strong> and <strong>NPS</strong> &mdash; a star or number scale, or the 0&ndash;10 &ldquo;how likely are you to recommend&rdquo; scale</li>' +
                '<li><strong>Matrix</strong> &mdash; several rows answered against the same set of columns</li>' +
                '<li><strong>Ranking</strong> &mdash; put a list in order (shuffled for each player by default)</li>' +
                '<li><strong>Pairwise</strong> &mdash; two options at a time; the player picks one or calls a tie, and results rank every option by how often it wins. A progress bar tells players when they have done enough, so a long list does not need every matchup from everyone.</li>' +
                '<li><strong>Short text, Paragraph, Number, Date</strong> &mdash; free-form answers</li>' +
                '<li><strong>Section</strong> and <strong>Image</strong> &mdash; headings and pictures that break up a long page without asking anything</li>' +
                '</ul>' +
                '<p>A Multiple choice, Dropdown, Yes / No, or Checkboxes question can drive <strong>skip logic</strong>, so a later question or page only shows when a chosen option was picked.</p>' +
                '<h3>Saving, Images and Skip Logic</h3>' +
                '<ul>' +
                '<li><strong>Saved pill</strong> &mdash; The header reads <strong>Saving&hellip;</strong>, <strong>Saved</strong>, or <strong>Not saved</strong>. Not saved means a field was left blank where it cannot be, or the change was refused; fix the field and it saves. If you see &ldquo;Your security token expired&rdquo;, reload the page; your login session changed.</li>' +
                '<li><strong>Images</strong> &mdash; Each image can be up to 2 MB (JPEG or PNG), and large pictures are shrunk to 1600 pixels on the longest side. A survey can hold up to 40 images and 40 MB in total. At the limit, the ORK first clears out images nothing uses any more (anything uploaded in the last hour is kept), then refuses the upload and tells you which limit you hit.</li>' +
                '<li><strong>Skip logic</strong> is one level deep: a question that depends on another cannot itself be something a third question depends on.</li>' +
                '<li><strong>Shuffle the options for each respondent</strong> always keeps an &ldquo;Other (please specify)&rdquo; option at the bottom.</li>' +
                '<li><strong>Ranking</strong> questions are shuffled for each player. A list the player never moved is not counted as an answer; on a required ranking they can press <strong>Keep this order</strong>.</li>' +
                '<li><strong>Pairwise</strong> scores a win as 1 point, a tie as a half point to each option, and a loss as 0; options are ranked by win percentage. The builder warns above 30 options, because each player then covers only a small slice of the matchups and you need more players for the ranking to settle.</li>' +
                '</ul>' +
                '<h3>Example: Poll Your Kingdom on Event Dates</h3>' +
                '<ol>' +
                '<li><strong>New Survey</strong> &mdash; under <strong>Manage Surveys</strong>, and give it a clear title such as &ldquo;Which weekend for Fall Quest?&rdquo;</li>' +
                '<li>Add a <strong>Checkboxes</strong> question and rename each option to a candidate date. Checkboxes let players pick more than one date; you can set an optional minimum and maximum. (Multiple choice allows only one pick.)</li>' +
                '<li>Open <strong>Audience</strong> and narrow it if you like, for example with <strong>Exclude retired accounts</strong>.</li>' +
                '<li>Under <strong>Schedule</strong> set a closing date, then press <strong>Open survey</strong> and share the link. See <a href="#help/surveys-running" class="orkdoc-xref" data-doc="surveys-running">Opening, Closing &amp; Sharing Surveys</a>.</li>' +
                '</ol>' +
                '<p>For a simple poll you usually do not need names. Leave the data gate on its default and read the totals; see The Data Gate in the opening and sharing article.</p>' +
                '<h3>Testing Your Survey</h3>' +
                '<p>Use <strong>Preview</strong> to walk through the survey without saving anything. You can also submit a test response from the preview; test responses are left out of results unless you tick <strong>Include test responses</strong>. A test response is always stored linked to your profile, even if you would normally choose otherwise, so do not read much into how it shows in a privacy split.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> <strong>Delete</strong> only works on a draft that has never collected a response. Once a survey has responses, close or archive it instead. <strong>Clone</strong> copies a survey into a new draft so you can run it again or for another group.</blockquote>'
            },
            {
              id: 'surveys-running',
              officer: true,
              title: 'Opening, Closing & Sharing Surveys',
              audience: 'officer',
              since: '3.5.7',
              related: ['surveys-building', 'surveys-results', 'surveys-answering'],
              body:'<h2>Opening, Closing &amp; Sharing Surveys</h2>' +
                '<h3>Audience</h3>' +
                '<p>The <strong>Audience</strong> section decides who can answer. A park survey reaches players whose home park is that park, and a kingdom survey reaches the kingdom and its principalities. An Amtgard-wide survey can be limited to a list of kingdoms. Within that scope you can narrow the audience further:</p>' +
                '<ul>' +
                '<li><strong>Exclude retired accounts</strong> &mdash; leaves out accounts marked retired.</li>' +
                '<li><strong>Attended in the last &hellip; months</strong> &mdash; only players with a recent sign-in at your park or in your kingdom. Leave it at 0 to turn it off.</li>' +
                '<li><strong>Attended an event</strong> &mdash; anyone signed in at one of your published events can answer, including visitors from other parks and kingdoms. This suits Coronation or event feedback.</li>' +
                '<li><strong>Minimum months played</strong> &mdash; players who have been playing at least this long.</li>' +
                '</ul>' +
                '<p>Good to know about audiences:</p>' +
                '<ul>' +
                '<li>You can move a draft survey to another office you hold. Once a survey has opened its scope is fixed, because respondents agreed to that office&rsquo;s officers seeing their answers. Clone it to run it elsewhere.</li>' +
                '<li>Attended-in-the-last-months counts sign-ins within that window, up to 120 months. For an event survey, make the window long enough to reach back to the event. On a park survey, a visitor whose event credit was recorded against their own park will not pass the months rule, so leave it at 0 if you want every attendee.</li>' +
                '<li>Minimum months played counts from the player&rsquo;s first sign-in or the &ldquo;playing since&rdquo; date on their profile.</li>' +
                '<li>A player the survey cannot reach is told why when they open it. Someone from outside your park or kingdom sees only the title and who it is for, never the description or questions.</li>' +
                '<li>Clone copies questions and images into a new draft with no open or close dates and no event audience, so set the schedule before opening it.</li>' +
                '</ul>' +
                '<h3>Opening and Closing</h3>' +
                '<ol>' +
                '<li><strong>Schedule</strong> &mdash; set the opening and closing dates.</li>' +
                '<li><strong>Open survey</strong> &mdash; press it to let players in.</li>' +
                '</ol>' +
                '<p>A future opening date does not open a survey by itself; you still press Open. A closing date that has passed closes an open survey automatically, or you can press <strong>Close survey</strong> at any time. Players see the closing date on the survey&rsquo;s first screen.</p>' +
                '<p>A survey cannot be opened until it has at least one question that records an answer.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Once a survey opens, its <strong>structure locks</strong>: you can no longer add, delete, retype, or reorder questions, options, or pages, so every response answers the same survey. Wording, help text, option labels, screens, audience, schedule, and promotion stay editable.</blockquote>' +
                '<h3>Letting Players Change Their Answers</h3>' +
                '<p>In <strong>Experience</strong>, tick <strong>Allow respondents to change their answers before the survey closes</strong> to let players come back and update what they sent. It is off by default and can be switched on or off while the survey is open. It suits long surveys, such as a big pairwise question, where players may want to come back later.</p>' +
                '<p>Behind the scenes, to let someone find their response again, the ORK keeps a private link from each response to the player who sent it, only while the survey is open. Nobody can see it anywhere, and it is removed when the survey closes or when you turn the setting off. If you share results while the survey is open, an edit can shift the shared totals by one person&rsquo;s answers.</p>' +
                '<p>Responses sent before you switched this on cannot be changed; those players see the usual &ldquo;already completed&rdquo; message.</p>' +
                '<h3>Promotion and the Share Link</h3>' +
                '<ul>' +
                '<li><strong>Site banner</strong> &mdash; Every new survey has <strong>Promote with a site banner</strong> turned on in the <strong>Promotion</strong> section. Untick it if you would rather reach players only by link.</li>' +
                '<li><strong>Share link</strong> &mdash; Use <strong>Share Link</strong> on the Surveys list (or the share link in Promotion) and <strong>Copy link</strong>. Posted in Discord or Facebook, the link unfurls as a card showing the survey&rsquo;s title, who it is for, any bonus credit, and the closing date.</li>' +
                '<li><strong>Available Surveys</strong> &mdash; Open surveys also appear automatically on eligible players&rsquo; My Amtgard tab and on your kingdom or park page.</li>' +
                '</ul>' +
                '<h3>The Data Gate</h3>' +
                '<p>In plain terms: the data gate is the last screen players see, where they choose how much about themselves is attached to their answers (their name and profile, just their kingdom and years played, or nothing). You do not set up anything for it.</p>' +
                '<p>For a simple date poll, leave it as it is. You will see totals for every answer whichever choice players make. You see a name beside an answer only for players who chose Any ORK Data; the others stay unnamed. Turning the gate off makes every response anonymous (and means no bonus credit can be given), which is also fine for a poll that does not need names.</p>' +
                '<p>Every survey ends with the identity choice described in <a href="#help/surveys-answering" class="orkdoc-xref" data-doc="surveys-answering">Answering Surveys</a>, unless you turn it off under <strong>Privacy</strong>. Its wording is fixed. If you turn it off, every response is stored as Anonymous Only and no bonus credit can be given. There is no &ldquo;always link&rdquo; setting.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Players who choose Any ORK Data were promised that only the officers and administrators running the survey would see their names. Keep the responses table and exported spreadsheets off shared screens and out of group chats.</blockquote>'
            },
            {
              id: 'surveys-results',
              officer: true,
              title: 'Survey Results',
              audience: 'officer',
              since: '3.5.7',
              related: ['surveys-running', 'surveys-building', 'release-utilization'],
              body:'<h2>Survey Results</h2>' +
                '<p>Click <strong>Results</strong> on a survey to see its responses as they come in.</p>' +
                '<h3>What the Results Page Shows</h3>' +
                '<ul>' +
                '<li><strong>Headline numbers</strong> &mdash; responses, response rate, completion, the median time to finish, and how respondents split across the three privacy choices.</li>' +
                '<li><strong>A chart for each question</strong>, shaped to its type, with how many answered out of how many were shown the question.</li>' +
                '<li><strong>Filters</strong> &mdash; kingdom, <strong>Privacy choice</strong>, date range, <strong>Include test responses</strong>, and <strong>Split results by</strong>, which splits every chart by the answers to one Multiple choice, Dropdown, or Yes / No question. Press <strong>Apply</strong> to use them. Applied filters are kept in the page address, so you can send the link to a co-officer.</li>' +
                '<li><strong>Responses table</strong> &mdash; one row per response, in a shuffled order so nobody can work out who wrote what. Click a row to read the whole response. Names appear only for respondents who chose Any ORK Data.</li>' +
                '<li><strong>Export</strong> &mdash; <strong>CSV</strong> downloads the rows your filters show; <strong>Analysis CSV</strong> and <strong>Codebook</strong> are for statistics tools.</li>' +
                '</ul>' +
                '<h3>Why a Number Shows a Dash</h3>' +
                '<p>Response rate and completion show &mdash; when they cannot be measured honestly: a kingdom, privacy-choice, or date filter is applied (the ORK knows who opened a survey, but not their kingdom, choice or date); the survey collected responses before openings were counted; or nobody has opened it yet. The median time to finish only counts Any ORK Data responses, because the other choices do not keep it.</p>' +
                '<p>Filtering by kingdom always leaves out Anonymous Only responses, which carry no kingdom; the page tells you how many were left out.</p>' +
                '<h3>Small Groups Stay Hidden</h3>' +
                '<p>A chart about three people is not anonymous, so the results page never shows a group smaller than five. If your filters leave fewer than five responses, charts say <strong>Too few responses to show</strong>; widen the date range or remove a filter. When you split results, small groups are hidden, and sometimes another group with them, so a hidden group cannot be worked out by subtraction.</p>' +
                '<h3>Sharing Results at Court</h3>' +
                '<ol>' +
                '<li><strong>Summary for sharing</strong> &mdash; press it at the top of the results page.</li>' +
                '<li><strong>Print</strong> &mdash; print the summary from your browser.</li>' +
                '</ol>' +
                '<p>The summary shows charts only: no responses table, no individual responses, and written comments replaced by a count. A caption states the filters, total responses, and date, so a filtered slice cannot be passed off as the whole picture.</p>' +
                '<p>Printing without the summary prints the charts, written comments, and &ldquo;Other&rdquo; answers, names included. The responses table never prints; use <strong>Export</strong> instead. If you quote a written comment at court, read it first and make sure nothing in it identifies the writer.</p>' +
                '<h3>Sharing Results with Kingdoms and Parks</h3>' +
                '<p>An Amtgard-wide survey can share its results with each kingdom, and a kingdom survey with each park, from the <strong>Privacy</strong> section. Choose whether each sees only its own players or everyone&rsquo;s results, and whether they see them as responses arrive or 24 hours after the survey ends. A shared view shows charts and counts only, never names, the responses table, or exports, and the small-group protection still applies. A park survey has nothing to share down. Sharing goes one level only; a park never receives results from an Amtgard-wide survey. Until shared results open, a kingdom or park sees a clock where its Results button would be.</p>' +
                '<h3>The Activity Log</h3>' +
                '<p>Each survey keeps a private log of who created, edited, opened, closed, cloned, cleared, viewed the responses table of, or exported it, with the filters used. There is no screen for it yet; an ORK administrator can read it for you.</p>' +
                '<h3>Clearing Results</h3>' +
                '<p>Survey managers see a <strong>Clear Results</strong> button that deletes every response so everyone can take the survey again. The confirmation says how many responses will be deleted and waits a few seconds before you can confirm. Bonus credits already given stay in place, and a player who retakes the survey does not earn a second one. Clearing removes test and real responses alike.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Clear Results permanently deletes every response and cannot be undone. Export the spreadsheet first if you might need the answers later.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> ORK administrators can also see survey and bonus-credit adoption across Amtgard in the <a href="#help/release-utilization" class="orkdoc-xref" data-doc="release-utilization">Release Feature Utilization</a> report in the Admin panel.</blockquote>'
            },
            {
              id: 'bonus-credits',
              title: 'Bonus Credits',
              audience: 'player',
              since: '3.5.7',
              related: ['amtgard-classes', 'surveys-answering', 'bonus-credits-managing', 'profile-sections'],
              body:'<h2>Bonus Credits</h2>' +
                '<p>A <strong>bonus credit</strong> is a class credit granted for something other than attendance, such as answering a survey or anything else your kingdom chooses to recognize. Bonus credits count toward your <strong>class levels</strong> exactly like attendance credits do, raising your level in the class they are given in.</p>' +
                '<p>Bonus credits are not attendance. They do not count toward park or kingdom attendance or voting eligibility, and they never create an event.</p>' +
                '<h3>Where They Appear</h3>' +
                '<p>On your profile&rsquo;s <strong>Class Levels</strong> tab, a class that includes bonus credits shows a small <strong>bonus</strong> badge with the number included. Below the class table, a <strong>Bonus Credits</strong> table lists each one with its category, who it came from, the class, the number of credits, the date, and who granted it.</p>' +
                '<h3>Survey Bonus Credits</h3>' +
                '<p>A kingdom or park can reward everyone who completes a survey with a bonus credit. Surveys that offer one show an <strong>Earns a bonus credit</strong> tag, and the last screen of the survey tells you about it.</p>' +
                '<ul>' +
                '<li>The credit is only given when you choose <strong>Any ORK Data</strong> at the end of the survey, so it has a profile to attach to.</li>' +
                '<li>It is granted when you submit, in a category named <strong>Survey Bonus &ndash;</strong> followed by the survey&rsquo;s title.</li>' +
                '<li>You can earn it once per survey, even if more than one kingdom or park turns credit on for it, and updating your answers never earns a second one.</li>' +
                '</ul>' +
                '<p>If you are banned or suspended when a credit comes due, it waits and posts when the sanction lifts. Credits can be fractional (in quarter steps), and a single grant is never worth more than 10.</p>' +
                '<h3>Credits from Other Kingdoms</h3>' +
                '<p>Normally only your own kingdom and park give you bonus credits. Your kingdom can also let other kingdoms grant you theirs &mdash; for example, a credit for answering another kingdom&rsquo;s event survey as a visitor. This is on by default, and your kingdom&rsquo;s officers can turn it off.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If a bonus credit is missing or wrong, ask your park or kingdom officers. They can grant, edit, or remove bonus credits.</blockquote>'
            },
            {
              id: 'bonus-credits-managing',
              officer: true,
              title: 'Managing Bonus Credits',
              audience: 'officer',
              since: '3.5.7',
              related: ['bonus-credits', 'surveys-building', 'kingdom-admin'],
              body:'<h2>Managing Bonus Credits</h2>' +
                '<p>Officers who can grant bonus credits see a <strong>Bonus Credits</strong> button at the top of their kingdom or park page. The window has up to four tabs, depending on your access:</p>' +
                '<ul>' +
                '<li><strong>Grant</strong> &mdash; Pick a <strong>Category</strong>, search for the <strong>Player</strong>, choose the <strong>Class</strong> and number of <strong>Credits</strong> (from 0.25 to 10 per grant, in quarter steps), and click <strong>Add</strong>. The list below shows who already holds the selected credit. A park page grants to the park&rsquo;s own members.</li>' +
                '<li><strong>Categories</strong> &mdash; Kingdom officers with create authority define what earns a credit: a <strong>Name</strong>, <strong>Credits per player</strong>, an optional description, and whether it <strong>Can be earned more than once</strong>. Categories can be archived and restored. Amtgard-wide categories defined by ORK administrators reach your kingdom only once you <strong>Adopt</strong> them.</li>' +
                '<li><strong>Granters</strong> &mdash; Appoint players who may grant and remove credits anywhere in the kingdom without holding an officer seat, either for <strong>All categories</strong> or one specific credit. Kingdom officers can always grant.</li>' +
                '<li><strong>Settings</strong> &mdash; <strong>Let this Kingdom&rsquo;s players receive bonus credits from other Kingdoms</strong>. On by default; turn it off to stop other kingdoms granting their credits to your players.</li>' +
                '</ul>' +
                '<p>Parks hand out credits but do not create categories; categories belong to the kingdom.</p>' +
                '<p><strong>How the amount works.</strong> <strong>Credits per player</strong> is the most one player can receive for a category in total, and granters may split it across classes. If you tick <strong>Can be earned more than once</strong>, it is instead the most for each grant. A park or kingdom officer needs edit authority on the park to grant, or must be a named granter.</p>' +
                '<h3>Rewarding a Survey</h3>' +
                '<p>Survey credit is switched on by a kingdom or park, not by whoever wrote the survey.</p>' +
                '<ol>' +
                '<li><strong>Credits</strong> &mdash; use that action on the Surveys list, or the <strong>Bonus credit</strong> card in the builder.</li>' +
                '<li><strong>Turn on credit</strong> &mdash; click it.</li>' +
                '</ol>' +
                '<p>The first time credit is switched on, the ORK creates a <strong>Survey Bonus</strong> category for that survey worth 1 credit per player.</p>' +
                '<ul>' +
                '<li>Credits post automatically, both for players who already answered and for everyone who answers afterward, as long as they chose Any ORK Data.</li>' +
                '<li>For an Amtgard-wide survey, a kingdom adopts the credit for its players and a park can follow. For a kingdom or park survey, the kingdom or park itself turns it on.</li>' +
                '<li><strong>Turn off credit</strong> stops credit for responses submitted after that moment. Credits already given stay.</li>' +
                '</ul>' +
                '<h3>Removing a Credit</h3>' +
                '<p>Officers can edit (class or amount only) or remove an individual bonus credit from the Bonus Credits table on the player&rsquo;s <strong>Class Levels</strong> tab, and anyone can undo a credit they granted themselves.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A credit an officer removes from a survey is not given again.</blockquote>'
            }
          ]
        },
        {
          id: 'qualification-tests',
          title: 'Qualification Tests',
          icon: 'fas fa-clipboard-check',
          articles: [
            {
              id: 'qualtests-taking',
              title: 'Taking a Qualification Test',
              audience: 'player',
              since: '3.5.4',
              related: ['qualtests-setup', 'profile-sections', 'award-specialty-reports', 'becoming-a-reeve', 'waivers-dues'],
              body:'<h2>Taking a Qualification Test</h2>' +
                '<p>Kingdoms can run the <strong>Reeve&rsquo;s Test</strong> and the <strong>Corpora Test</strong> right in the ORK. You take the test on your own time, it grades itself, and a passing score is written straight into your official qualifications. Each test is opt-in per kingdom, so you only see a test once your kingdom has turned it on.</p>' +
                '<h3>Before You Begin</h3>' +
                '<p>Your kingdom decides these. The rules screen appears right after you click <strong>Take Test</strong> and before the first question, and its <strong>&times;</strong> close button lets you back out without starting. The ORK has no way to preview the rules from the Qualifications card, so if you want to know first, ask your Guildmaster of Reeves or monarchy:</p>' +
                '<ul>' +
                '<li><strong>Open book or not.</strong> Your kingdom can write <strong>Instructions</strong> that appear on a screen before the first question, along with the number of questions and the percentage you need to pass. Whether you may use the rulebook is up to your kingdom and will be written there if they chose to say. If your kingdom wrote no instructions, the test starts at the first question as soon as you click <strong>Take Test</strong>, so check with your Guildmaster of Reeves or monarchy first if you are unsure.</li>' +
                '<li><strong>Pass mark and number of questions.</strong> Both are set by your kingdom. When there are instructions, the screen reads like &ldquo;10 questions &middot; 70% required to pass&rdquo;.</li>' +
                '<li><strong>How many tries.</strong> If your kingdom limits retakes, the test window you open with <strong>Take Tests</strong> shows <strong>Retakes used</strong> (for example 0 of 3) before you start.</li>' +
                '<li><strong>How long a pass lasts.</strong> The length (a set number of days from passing, or a fixed date) is also a kingdom choice. After you pass, the card shows <strong>Until</strong> and the date. Before you pass, ask your Guildmaster of Reeves or monarchy.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Once you click <strong>Begin Test</strong> there is no pause or resume. If you leave, close the window, or your phone dies, the progress is lost and you start over with a fresh random set of questions. An attempt you leave unfinished is not recorded and does not count against your retake limit. Only a test you finish with <strong>Submit Test</strong> counts.</blockquote>' +
                '<h3>Starting a Test</h3>' +
                '<ol>' +
                '<li>Go to your own profile and find the <strong>Qualifications</strong> card in the sidebar, which shows your Reeve and Corpora status.</li>' +
                '<li>Click <strong>Take Tests</strong>. (If no test is ready but you have taken one before, the button reads <strong>Test History</strong>.)</li>' +
                '<li>Each test shows whether you have <strong>Passed</strong> (with your score and expiration date), <strong>Expired</strong>, <strong>Not passed yet</strong>, or <strong>Not yet taken</strong>, plus how many retakes you have used.</li>' +
                '<li>Click <strong>Take Test</strong> (or <strong>Retake Test</strong>), read the kingdom&rsquo;s instructions, and click <strong>Begin Test</strong>.</li>' +
                '</ol>' +
                '<p>If a test says it isn&rsquo;t ready yet, your kingdom is still putting the questions together. Check back soon.</p>' +
                '<h3>I Don&rsquo;t See a Take Tests Button</h3>' +
                '<ul>' +
                '<li>The button only appears on <strong>your own</strong> profile, not someone else&rsquo;s.</li>' +
                '<li>The test must be switched on for your kingdom (a monarchy decision) and a version must be published with enough questions. If your kingdom has not turned tests on, the card shows only your Reeve and Corpora status and no button. If a test is on but has no published questions, the card has no button either, unless you have past attempts, in which case it reads <strong>Test History</strong>.</li>' +
                '<li>The test counts under the kingdom of your home park, so a recent move can matter.</li>' +
                '<li>If you are not sure, ask your Guildmaster of Reeves, Prime Minister or Monarch whether the ORK test is in use. If it is not, they can enter your qualification by hand.</li>' +
                '</ul>' +
                '<h3>Answering Questions</h3>' +
                '<p>Questions come one at a time and are drawn at random, so every player gets a different mix. Pick your answer and press <strong>Submit Answer</strong>. Depending on your kingdom&rsquo;s settings, a wrong answer may show you the correct one.</p>' +
                '<ul>' +
                '<li><strong>Single-answer questions</strong> have round buttons; choose the one correct answer.</li>' +
                '<li><strong>Select-all-that-apply questions</strong> have square checkboxes. You must pick every correct option to get the question right; they are scored all-or-nothing.</li>' +
                '</ul>' +
                '<p>When you finish, press <strong>Submit Test</strong>. You see your score right away, and a passing score sets off a little confetti. If you leave a test partway through, that attempt is not recorded.</p>' +
                '<h3>Reporting a Question</h3>' +
                '<p>If a question looks wrong, you can flag it without leaving the test:</p>' +
                '<ol>' +
                '<li><strong>Report question</strong> &mdash; click it on the question.</li>' +
                '<li>Choose a reason: <strong>Question is worded poorly</strong>, <strong>My answer was correct</strong>, <strong>This has not been updated for recent changes</strong>, or <strong>Other</strong>.</li>' +
                '<li>Add a description and send the report.</li>' +
                '</ol>' +
                '<p>Your kingdom&rsquo;s test managers review reported questions.</p>' +
                '<h3>If You Don&rsquo;t Pass</h3>' +
                '<ul>' +
                '<li>You see your score right away. A failed attempt never removes a qualification you already hold.</li>' +
                '<li>There is no waiting period in the ORK: unless your kingdom limits retakes, you can click <strong>Retake</strong> straight away.</li>' +
                '<li>Each attempt draws a fresh random set from the kingdom&rsquo;s question bank, so some questions may come up again.</li>' +
                '<li>Your attempts are counted in the <strong>Take Tests</strong> window as <strong>Retakes used</strong>, for example <strong>2 of 3</strong>, or just a count if there is no limit.</li>' +
                '<li>If you hit the limit, the card says to reach out to your local monarchy. Your kingdom&rsquo;s test managers can reset the count for the test or raise the limit. See <a href="#help/qualtests-setup" class="orkdoc-xref" data-doc="qualtests-setup">Setting Up Qualification Tests</a>.</li>' +
                '</ul>' +
                '<h3>Validity and Retakes</h3>' +
                '<ul>' +
                '<li>Your kingdom decides how long a pass stays valid: a set number of days from passing, or until a fixed date (often an officer changeover). The Qualifications card shows <strong>Until</strong> with the date, or <strong>Expired</strong> once it passes.</li>' +
                '<li>Your kingdom may limit how many times you can take a test. Every test you submit counts toward the limit, pass or fail, and the <strong>Take Tests</strong> window shows <strong>Retakes used</strong> (for example 2 of 3). If you reach the limit, you are asked to contact your local monarchy, who can reset the count or raise the limit. Leaving a test without pressing <strong>Submit Test</strong> does not use one up.</li>' +
                '<li>A pass sets your qualification to the new expiration date, counted from the day you passed. If you pass again before the old one runs out, the new date replaces the old one. A failed attempt never removes a qualification you already hold.</li>' +
                '<li>Use <strong>View past attempts</strong> to review earlier attempts and your answers. Your attempts are visible to you and to your kingdom&rsquo;s test managers and test officers (through the results report). If your kingdom turned off <strong>Display correct answer on incorrect</strong>, the review will not show you the right answers either.</li>' +
                '<li>The test counts under the kingdom of your home park. You take it from your own profile; officers cannot take it for you.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Read the instructions card before you press <strong>Begin Test</strong>. Whether you may use the rulebook is up to your kingdom, and it is written there. The ORK cannot enforce it either way.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Officers can still set qualifications by hand with the pencil icon on the Qualifications card, for players who qualified outside the ORK or before the tests existed. Ask a park officer with edit authority over your park, usually the Prime Minister or Monarch, and ask your kingdom what proof it wants. The ORK does not send a reminder before a qualification expires, so check the <strong>Until</strong> date on your card (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</blockquote>'
            },
            {
              id: 'becoming-a-reeve',
              title: 'Becoming a Reeve',
              audience: 'player',
              related: ['qualtests-taking', 'waivers-dues', 'tournaments-overview', 'weather', 'amtgard-classes', 'glossary'],
              body:'<h2>Becoming a Reeve</h2>' +
                '<p>A <strong>Reeve</strong> is a referee: someone who keeps battlegames and tournaments fair and safe. This page is the one place that points to everything in the ORK help library a new Reeve is likely to need. What it takes to be a Reeve, and what you are allowed to do as one, is decided by your kingdom&rsquo;s Corpora, not by the ORK.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Already a Reeve?</strong> To check whether Reeves are currently qualified, use the <strong>Reeve Qualified</strong> report: see <em>Checking Whether Other Reeves Are Qualified</em> in <a href="#help/award-specialty-reports" class="orkdoc-xref" data-doc="award-specialty-reports">Award &amp; Specialty Reports</a>.</blockquote>' +
                '<h3>1. Find out your kingdom&rsquo;s rules</h3>' +
                '<p>Ask your kingdom&rsquo;s <strong>Guildmaster of Reeves</strong> (GMR; see <a href="#help/glossary" class="orkdoc-xref" data-doc="glossary">Glossary</a>) what you need: whether you must pass the test, whether it is open-book, how long a pass lasts, and what else your kingdom asks of Reeves.</p>' +
                '<h3>2. Take the test</h3>' +
                '<p>If your kingdom runs its Reeve&rsquo;s Test in the ORK, open your own profile, find the <strong>Qualifications</strong> card, and click <strong>Take Tests</strong>. The instructions, number of questions, pass mark, and retake limit are set by your kingdom. See <a href="#help/qualtests-taking" class="orkdoc-xref" data-doc="qualtests-taking">Taking a Qualification Test</a>.</p>' +
                '<h3>3. Check your card</h3>' +
                '<p>A pass writes <strong>Reeve Qualified</strong> to your Qualifications card with an <strong>Until</strong> date. The ORK does not remind you before it expires, so note the date. If you qualified outside the ORK, ask a park officer to enter it by hand. See <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>.</p>' +
                '<h3>4. Know where you will meet the ORK as a Reeve</h3>' +
                '<ul>' +
                '<li><a href="#help/tournaments-overview" class="orkdoc-xref" data-doc="tournaments-overview">Tournaments Overview</a> &mdash; the ORK tournament tools. They do not verify anyone&rsquo;s Reeve qualification, so that stays your kingdom&rsquo;s job.</li>' +
                '<li><a href="#help/weather" class="orkdoc-xref" data-doc="weather">Weather Forecasts &amp; Safety</a> &mdash; forecasts for your park day and event, useful when deciding whether conditions are safe.</li>' +
                '<li><a href="#help/amtgard-classes" class="orkdoc-xref" data-doc="amtgard-classes">Amtgard Classes</a> &mdash; Reeve is also a class you can play and earn credits in.</li>' +
                '</ul>' +
                '<h3>5. Ask what else your kingdom requires</h3>' +
                '<p>The ORK only records the test result and its date. It does not track sponsorship, mentoring, a practical check, a ceremony, or any other step. Those are set by your kingdom&rsquo;s Corpora and run by your Guildmaster of Reeves, so ask them what comes after the test and how your kingdom wants you to show it. The ORK shows your Reeve status in one place only: the <strong>Qualifications</strong> card on your profile. Anyone signed in, not only officers, can list Reeve-qualified players with the <strong>Reeve Qualified</strong> report on the kingdom or park page; see <a href="#help/award-specialty-reports" class="orkdoc-xref" data-doc="award-specialty-reports">Award &amp; Specialty Reports</a>.</p>' +
                '<p>The <strong>Corpora Test</strong> is a separate test about your kingdom&rsquo;s governing rules (its Corpora), and it sets <strong>Corpora Qualified</strong> on your card. It is not part of the Reeve&rsquo;s Test, and your kingdom decides who needs it.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Passing the ORK test records your result. It does not by itself make you a kingdom Reeve; your kingdom&rsquo;s own process decides that, and step 5 is how you find out what that process is.</blockquote>'
            },
            {
              id: 'qualtests-setup',
              officer: true,
              title: 'Setting Up Qualification Tests',
              audience: 'officer',
              since: '3.5.4',
              related: ['qualtests-questions', 'qualtests-results', 'qualtests-taking', 'kingdom-admin'],
              body:'<h2>Setting Up Qualification Tests</h2>' +
                '<h3>Who Can Do What</h3>' +
                '<ul>' +
                '<li><strong>Turn a test on</strong> &mdash; anyone who can open the kingdom page&rsquo;s <strong>Admin</strong> panel, in practice the monarchy.</li>' +
                '<li><strong>Run a test</strong> (settings, questions, publishing) &mdash; the Monarch, Regent, Prime Minister, GMR, anyone with kingdom edit authority, and any appointed <strong>Test Manager</strong>.</li>' +
                '<li><strong>Take a test</strong> &mdash; any logged-in player of the kingdom, once the test is on and published.</li>' +
                '</ul>' +
                '<p>The test tools live on the kingdom page under the <strong>Admin Tasks</strong> tab, in the <strong>Tests</strong> group: <strong>Configure Tests</strong>, <strong>Reeve&rsquo;s Test Questions</strong>, <strong>Corpora Test Questions</strong>, and the results reports.</p>' +
                '<h3>Getting Started</h3>' +
                '<ol>' +
                '<li><strong>Turn the test on</strong> &mdash; Kingdom page &rarr; <strong>Admin</strong> &rarr; <strong>Configuration</strong>, set <strong>Reeve&rsquo;s Test</strong> and/or <strong>Corpora Test</strong> to Yes, and <strong>Save Configuration</strong>. Players see nothing until a version is also published, so it is safe to do this first.</li>' +
                '<li><strong>Save your settings</strong> &mdash; <strong>Configure Tests</strong>, adjust each test, and press <strong>Save Settings</strong>. Until you save, the page shows a &ldquo;Never saved&rdquo; notice and only defaults are in effect.</li>' +
                '<li><strong>Write your questions</strong> &mdash; see <a href="#help/qualtests-questions" class="orkdoc-xref" data-doc="qualtests-questions">Managing Test Questions</a>.</li>' +
                '<li><strong>Publish</strong> &mdash; set the rules or Corpora version label on the draft and press <strong>Publish</strong>. The button stays disabled until the version has a label, enough active questions to fill a test, and every question has at least two answers with one marked correct.</li>' +
                '</ol>' +
                '<h3>Test Settings</h3>' +
                '<ul>' +
                '<li><strong>Questions per test</strong> &mdash; how many questions each player is asked, drawn at random. Keep your bank comfortably larger than this.</li>' +
                '<li><strong>Pass % required</strong> &mdash; the score needed to pass.</li>' +
                '<li><strong>Validity</strong> &mdash; <strong>Days from passing</strong> (a rolling window) or <strong>Until date</strong> (everyone expires on the same date). If you line it up with an officer changeover, leave a week or two of slack.</li>' +
                '<li><strong>Max retakes</strong> &mdash; attempts allowed per player; 0 means unlimited. Every submitted test counts, pass or fail, so a limit of 3 means three submitted tests in total.</li>' +
                '<li><strong>Display correct answer on incorrect</strong> &mdash; whether a wrong answer reveals the right one, during the test and when reviewing past attempts.</li>' +
                '<li><strong>Instructions</strong> &mdash; text shown before the test begins, such as whether the rulebook may be consulted.</li>' +
                '<li><strong>Opt-in to share questions</strong> (Reeve&rsquo;s Test only) &mdash; share your published questions with other kingdoms and gain access to the shared library.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Changing <strong>Validity</strong>, the pass mark, or the question count affects tests taken from then on. Qualifications already earned keep the expiry they were given. A pass writes the player&rsquo;s Reeve or Corpora qualification and its end date, replacing whatever date was there, including one set by hand. A fail never removes a qualification. Nothing switches a qualification off when its date passes; it simply shows as <strong>Expired</strong>.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The ORK runs the test and records the result. Everything else is your Corpora&rsquo;s call: whether Reeve and Corpora tests are required, how often they must be retaken, who may be a Reeve, and whether the test is open-book. Put anything players need to know in <strong>Instructions</strong>. The ORK cannot check that a player followed them.</blockquote>' +
                '<h3>Test Managers</h3>' +
                '<p>On <strong>Configure Tests</strong>, the <strong>Test Managers</strong> card lets you hand the tests to a subject-matter expert without making them an officer:</p>' +
                '<ol>' +
                '<li><strong>Test Managers</strong> &mdash; find the card on Configure Tests.</li>' +
                '<li>Search for the player.</li>' +
                '<li><strong>Add Manager</strong> &mdash; click it.</li>' +
                '</ol>' +
                '<p>They can manage both of the kingdom&rsquo;s tests and gain no other kingdom powers.</p>' +
                '<h3>Resetting Retakes</h3>' +
                '<p>When a retake limit is set, <strong>Reset Retakes</strong> on Configure Tests resets the count for every player on that test, which is handy after you rewrite a batch of questions. There is no button on another player&rsquo;s profile to reset just one person, so if only one player is stuck at the limit, you either reset everyone or raise <strong>Max retakes</strong> for a while.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Reset Retakes applies to every player on the test and cannot be undone.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The GMR can run the tests but does not see the kingdom <strong>Admin</strong> button, so the monarchy flips the on/off switch. If the Admin Tasks tab has no Tests group for you, ask the monarchy to check your officer record or add you as a Test Manager.</blockquote>'
            },
            {
              id: 'qualtests-questions',
              officer: true,
              title: 'Managing Test Questions',
              audience: 'officer',
              since: '3.5.4',
              related: ['qualtests-setup', 'qualtests-results', 'qualtests-taking'],
              body:'<h2>Managing Test Questions</h2>' +
                '<p>Open <strong>Reeve&rsquo;s Test Questions</strong> or <strong>Corpora Test Questions</strong> from the Tests group on the kingdom&rsquo;s Admin Tasks tab.</p>' +
                '<h3>Adding Questions</h3>' +
                '<ul>' +
                '<li><strong>Add Question</strong> &mdash; write the question, choose <strong>Single correct answer</strong> or <strong>Multiple correct (select all that apply)</strong>, and add answer choices. The <strong>Quick Answers</strong> buttons fill in True / False or Yes / No. A select-all question may have just one correct answer.</li>' +
                '<li><strong>Bulk Import</strong> &mdash; paste up to 200 questions at once, separated by blank lines. The first line is the question and the following lines are answers, with <strong>*</strong> in front of each correct one. Two or more starred answers make a select-all question; put <strong>[multi]</strong> on its own line above a select-all question that has only one correct answer. Click <strong>Parse &amp; Preview</strong>, then <strong>Import Questions</strong>.</li>' +
                '<li><strong>Add from Library</strong> (Reeve&rsquo;s Test only) &mdash; browse the <strong>Global Question Library</strong> of questions other kingdoms have shared and click <strong>Add</strong>. You get your own independent copy to edit as you like, badged with the kingdom it came from. Questions you already have are hidden, and the library never shows which answer is correct. Your kingdom must opt in to sharing to use the library.</li>' +
                '</ul>' +
                '<p>Use <strong>Export Draft</strong> or <strong>Export Live Test</strong> to download a version as text in the same format Bulk Import reads, so a question bank can be copied or backed up. Archived questions are left out of the export. Old versions can be exported from their <strong>View</strong> window with <strong>Export as text</strong>.</p>' +
                '<h3>Checking Your Work</h3>' +
                '<ul>' +
                '<li><strong>Preview Draft</strong> and <strong>Preview Live Test</strong> draw a sample test so you can see what players will see, including <strong>Draw Again</strong> for a different mix.</li>' +
                '<li><strong>Duplicate</strong> (on a question&rsquo;s row) makes a copy to reword, which is handy for a question that changed with a new rules edition.</li>' +
                '<li><strong>Archive</strong> retires a question, and <strong>Restore</strong> brings it back. Tick several questions to archive or restore them together.</li>' +
                '<li><strong>Reset Stats</strong> clears the right/wrong counts for one question, for example after you rewrite it.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Write each question so it has one defensible answer under your current rules and Corpora, and name the edition in the version label. Mixed-up or ambiguous questions are what players report most, and every report lands in front of you.</blockquote>' +
                '<h3>Versions</h3>' +
                '<p>Questions belong to <strong>versions</strong>. Your first question creates a <strong>Draft</strong> version; publishing it makes it the <strong>Live</strong> test. To change the test without disturbing the one players are taking, press <strong>Start next version</strong>: new questions go into the draft, and the live test keeps running unchanged until you publish. Previous versions are kept for reference. If you start a draft and change your mind, use <strong>Discard draft</strong>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Editing a question edits it in every version that uses it, including the live test. The question form warns you when a question is live.</blockquote>' +
                '<p>Questions are never deleted, only archived, so players reviewing old attempts still see what they were asked.</p>' +
                '<h3>Reported Questions</h3>' +
                '<p>Questions players have reported show a count. Open the report to read the reasons and who reported it, then edit the question or click <strong>Clear Flags</strong>. Heavily reported questions are also marked in the shared library.</p>'
            },
            {
              id: 'qualtests-results',
              officer: true,
              title: 'Test Results Reports',
              audience: 'officer',
              since: '3.5.4',
              related: ['qualtests-setup', 'qualtests-questions', 'award-specialty-reports'],
              body:'<h2>Test Results Reports</h2>' +
                '<p>Once a test is switched on, <strong>Reeve&rsquo;s Test Results</strong> and <strong>Corpora Test Results</strong> appear in the Tests group on the kingdom&rsquo;s Admin Tasks tab.</p>' +
                '<ul>' +
                '<li>The report lists everyone who has attempted the test, one row per player showing the date of their most recent attempt, their <strong>Player</strong> and <strong>Park</strong>, the <strong>Score</strong> with a Pass or Fail tag, and <strong>Qualified Until</strong>. Expired rows are grayed out. Use the <strong>All</strong>, <strong>Passed</strong>, and <strong>Failed</strong> buttons to filter.</li>' +
                '<li>A player whose latest attempt failed can still show a <strong>Qualified Until</strong> date, because an earlier pass is still running. The score and the expiry are separate facts.</li>' +
                '<li>Summary cards show <strong>Active Qualified</strong>, <strong>Pass Rate (6 mo)</strong>, <strong>Active Questions</strong>, and <strong>Flagged Questions</strong>. Active Qualified counts players whose home park is in your kingdom and who have signed in to a chapter in the last 6 months, and shows how many of them hold an unexpired qualification. The pass rate is passing attempts out of all attempts in the last 6 months.</li>' +
                '<li>Click <strong>History</strong> on a row for a player&rsquo;s full attempt log, and open an attempt to see each question exactly as it was asked, their pick, and the correct answer.</li>' +
                '<li>Use <strong>Export CSV</strong> or <strong>Print</strong> to take the list offline.</li>' +
                '</ul>' +
                '<p>Every attempt is stamped with the version and rules label it was taken on, so years later you can still tell which edition of the rules a player was tested against. A pass writes to the player&rsquo;s official Reeve or Corpora qualification, so every existing report that reads qualifications keeps working.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> The report shows players&rsquo; names, parks, scores, and the answers they chose. Share the CSV or printout only as your kingdom&rsquo;s policy allows, and keep it to the people who need it, such as the GMR and the monarchy.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A qualification earned outside the ORK, or set by hand on a profile, will not appear in this report, because it lists only people who took the test here. Those players still show on their own profile and in any report that reads qualifications. Who may see this report is the same group who can run the tests: the Monarch, Regent, Prime Minister, GMR, kingdom editors, and Test Managers.</blockquote>'
            }
          ]
        },
        {
          id: 'reports',
          title: 'Reports',
          icon: 'fas fa-chart-bar',
          articles: [
            {
              id: 'reports-overview',
              title: 'Reports Overview',
              audience: 'player',
              related: ['attendance-roster-reports', 'award-specialty-reports', 'population-explorer', 'player-recruitment', 'working-with-tables'],
              body:'<h2>Reports Overview</h2>' +
                '<p>The ORK includes a comprehensive reporting system that lets you view attendance trends, player rosters, award standings, and more. Most reports are accessed from the <strong>Reports</strong> tab on a kingdom or park profile page.</p>' +
                '<h3>Where to Find Reports</h3>' +
                '<ul>' +
                '<li><strong>Kingdom profile &rarr; Reports tab</strong> &mdash; Kingdom-wide reports covering all parks.</li>' +
                '<li><strong>Park profile &rarr; Reports tab</strong> &mdash; Reports scoped to a single park.</li>' +
                '</ul>' +
                '<h3>The Kingdom Reports Tab</h3>' +
                '<p>On a kingdom or principality profile, the Reports tab is organized into these groups:</p>' +
                '<ul>' +
                '<li><strong>Players</strong> &mdash; Player Roster, Active Players, Dues Paid, Waivered, Unwaivered, Suspended, Player Attendance, Waivered Attendance, Voting Eligible (participating kingdoms only), Reeve Qualified, Corpora Qualified, Player Status Reconciliation, Guilds, <strong>Population Explorer</strong>, <strong>Player Recruitment</strong> (officers only), Hall of Legends, and the Park Officer Directory.</li>' +
                '<li><strong>Awards</strong> &mdash; Recommendations (when your kingdom makes them visible, or you manage the kingdom), Knights &amp; Masters, Court Report, Knights, Masters, Kingdom-level Awards, Class Masters/Paragons, Ladder Award Grid, Custom Awards, Knight Beltline Explorer, Paragon Beltline Explorer, and <strong>Award Explorer</strong>.</li>' +
                '<li><strong>Attendance</strong> &mdash; Past Week, Past Month, Past 3 Months, Past 6 Months, Past 12 Months, All Time, Event Attendance, Park Attendance Explorer, and New Player Attendance.</li>' +
                '<li><strong>Other</strong> &mdash; Park and player heraldry galleries and the Park Distance Matrix.</li>' +
                '<li><strong>Find</strong> &mdash; Search for players, companies &amp; households, events, and units.</li>' +
                '</ul>' +
                '<h3>The Park Reports Tab</h3>' +
                '<p>A park profile\'s Reports tab has three groups:</p>' +
                '<ul>' +
                '<li><strong>Players</strong> &mdash; Player Roster, Inactive Players, Active Players, Dues Paid, Waivered Players, Unwaivered Players, Suspended Players, Player Attendance, Waivered Attendance, Voting Eligible (participating kingdoms only), Reeve Qualified, Corpora Qualified, Player Status Reconciliation, Park Guilds, Closest Parks, <strong>Population Explorer</strong>, and <strong>Player Recruitment</strong> (officers only).</li>' +
                '<li><strong>Attendance</strong> &mdash; Past Week through All Time, plus Event Attendance.</li>' +
                '<li><strong>Awards</strong> &mdash; Recommendations (when visible to you), Player Awards, Class Masters, Ladder Award Grid, Custom Awards, Court Report, and <strong>Award Explorer</strong>.</li>' +
                '</ul>' +
                '<h3>Reports Outside the Reports Tab</h3>' +
                '<ul>' +
                '<li><strong>Park Activity</strong>, <strong>Inactive Parks</strong>, and <strong>Inactive Kingdoms</strong> are administrative reports opened from the admin pages (see <a href="#help/park-activity" class="orkdoc-xref" data-doc="park-activity">Park Activity Report</a> and <a href="#help/inactivity-reports" class="orkdoc-xref" data-doc="inactivity-reports">Inactive Parks &amp; Kingdoms</a>).</li>' +
                '<li>Closest Parks shows distances in both miles and kilometres, with parks and kingdoms linked to their profiles.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Reeve?</strong> To check who is Reeve or Corpora qualified, use the <strong>Reeve Qualified</strong> and <strong>Corpora Qualified</strong> reports in the Players group; the section <em>Checking Whether Other Reeves Are Qualified</em> in <a href="#help/award-specialty-reports" class="orkdoc-xref" data-doc="award-specialty-reports">Award &amp; Specialty Reports</a> explains them, and <a href="#help/becoming-a-reeve" class="orkdoc-xref" data-doc="becoming-a-reeve">Becoming a Reeve</a> covers becoming one.</blockquote>' +
                '<h3>Public vs. Restricted Reports</h3>' +
                '<p>Visitors who are not logged in see a short list: the Player Roster, the Park Officer Directory, Knights &amp; Masters, the Past 6 Months attendance report, and Event Attendance. A <strong>Log in</strong> notice at the top of the tab is a reminder that signing in shows the full list. Some reports are further limited to officers or administrators, depending on the data involved; <a href="#help/player-recruitment" class="orkdoc-xref" data-doc="player-recruitment">Player Recruitment</a>, for example, is only for officers of that park or kingdom. The Court Report, Population Explorer, Award Explorer, and the All Time attendance report all need a signed-in account.</p>' +
                '<h3>What the Numbers Count</h3>' +
                '<ul>' +
                '<li><strong>Who belongs to a kingdom or park</strong> is decided by the player\'s home park and kingdom. Attendance reports count sign-ins by where they were recorded, so visitors show up at the park they visited.</li>' +
                '<li><strong>Principalities</strong> are included in a kingdom\'s reports and statistics only when the kingdom has turned on <strong>Include Principality in Statistics</strong>.</li>' +
                '<li><strong>Dues</strong> come from the recorded dues (not revoked, running through today or for life), not from a roster flag.</li>' +
                '<li><strong>Online sign-ins</strong> are included in the attendance reports and rosters. The kingdom\'s Count Online Attendance setting affects only Voting Eligibility.</li>' +
                '<li><strong>Suspended players and Legends</strong> are left out of the active-player counts.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If a report you expect to see is missing, make sure you are logged in and have the appropriate officer role for that kingdom or park. Many reports are wide tables that work best on a full-size screen rather than a phone.</blockquote>'
            },
            {
              id: 'attendance-roster-reports',
              officer: true,
              title: 'Attendance & Roster Reports',
              audience: 'officer',
              related: ['attendance-reports', 'reports-overview', 'waivers-dues', 'voting-eligibility'],
              body:'<h2>Attendance &amp; Roster Reports</h2>' +
                '<p>These reports help officers track who is playing, how often, and whether they meet activity requirements.</p>' +
                '<h3>Attendance Summary</h3>' +
                '<p>Shows total attendance counts for a kingdom or park over a configurable time period. Trend indicators compare the current period to the previous one so you can see whether activity is growing or declining.</p>' +
                '<h3>All Time Attendance for a Kingdom</h3>' +
                '<p>The <strong>All Time</strong> report for a kingdom reads every sign-in the kingdom has ever recorded, so it is much slower than the shorter periods. Before it starts, the ORK asks you to confirm (&ldquo;All-time attendance is a big report&rdquo;) and, once you choose <strong>Continue</strong>, shows a &ldquo;Building the report&rdquo; notice.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Leave the page open and do not click again &mdash; the All Time report can take up to a minute.</blockquote>' +
                '<ul>' +
                '<li>The All Time report requires you to be logged in.</li>' +
                '<li>If the same report is already being built (for example, after a second click), you see <strong>This report is already being built</strong>. The page checks again by itself every 10 seconds.</li>' +
                '<li>If the report runs too long, the site stops it so other pages stay fast and shows <strong>This report took too long</strong>, with a <strong>Try again</strong> link. It usually works on a second try, and a shorter period loads right away.</li>' +
                '<li>Once built, the report is kept for a few minutes, so opening it again soon afterwards is quick.</li>' +
                '</ul>' +
                '<p>Park and event attendance reports are small and load without these steps.</p>' +
                '<h3>Park Attendance Explorer</h3>' +
                '<p>An interactive report that lets you dig into attendance patterns. Choose a time range and a grouping period (weekly, monthly, quarterly, or annually). In <strong>All Parks</strong> mode, you see one row per park with sign-in totals, unique players, and member thresholds. In <strong>Single Park</strong> mode, you see a player-by-period pivot table showing exactly when each person attended. Options include filtering to local players only and setting a minimum sign-in count.</p>' +
                '<p><strong>Grid View</strong> (All Parks mode) pivots the table so each park becomes a row and each time period becomes a column &mdash; with an average column shown first &mdash; making it easy to scan a whole kingdom\'s attendance trend at a glance. You can switch the grid to show either total sign-ins or unique players per period.</p>' +
                '<p><strong>Local Players Only</strong> narrows the results to players whose home park is the one being viewed, filtering out visitors from other chapters. In Single Park mode this focuses the player pivot on your own members; it is also available alongside Grid View.</p>' +
                '<p>When you group by <strong>year</strong>, the player roster is bucketed by year so you can compare who attended in each year side by side &mdash; a quick way to spot returning members and year-over-year changes.</p>' +
                '<p><strong>Export CSV</strong> and <strong>Print</strong> work in Single Park mode as well as All Parks mode. The single-park table is sorted by each player\'s total sign-ins, highest first.</p>' +
                '<h3>New Player Attendance</h3>' +
                '<p>Tracks players who first appeared in the system within a configurable date window (default 90 days). Useful for measuring new-player retention by showing how many of those newcomers returned for additional visits. To compare newcomers by how they found Amtgard, use <a href="#help/player-recruitment" class="orkdoc-xref" data-doc="player-recruitment">Player Recruitment</a>.</p>' +
                '<h3>Event Attendance</h3>' +
                '<p>Lists events hosted by a kingdom or park along with their attendance counts, making it easy to compare event turnout.</p>' +
                '<h3>Active Player Roster</h3>' +
                '<p>Lists all players who meet the minimum attendance requirement set in your kingdom&rsquo;s configuration. Includes persona, park, waiver status, and dues status columns.</p>' +
                '<p>The minimums (weeks attended, sign-in days, credits, and a monthly cap on credits that count) are the kingdom\'s own configuration, and the report counts the last six months by default. Sign-ins are counted anywhere in the kingdom, not only at the player\'s home park. Suspended players and Legends (In Memoriam) are left out. For a kingdom with principalities, principality players and parks are included only when the kingdom has turned on <strong>Include Principality in Statistics</strong>.</p>' +
                '<p><strong>Player Attendance</strong> and <strong>Waivered Attendance</strong> use the same activity counts as the Active Players report and carry dues status (and, for Waivered Attendance, waiver status) beside them. Their page titles are &ldquo;Active Dues Paid&rdquo; and &ldquo;Active Waivered Dues Paid&rdquo;. Check the page itself for whether lapsed players are listed or dropped before you quote a total from it.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Active and Inactive depend on your kingdom\'s configured minimums, so the same player can be active in one kingdom and inactive in another. The kingdom\'s Count Online Attendance setting affects only Voting Eligibility (see <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a>), not these rosters.</blockquote>' +
                '<h3>Inactive Player Roster</h3>' +
                '<p>Players who have not met the attendance threshold. Helpful for identifying members who may have moved away or stopped playing.</p>' +
                '<h3>Other Roster Variants</h3>' +
                '<ul>' +
                '<li><strong>Waivered / Unwaivered</strong> &mdash; Filters the roster by waiver status.</li>' +
                '<li><strong>Suspended</strong> &mdash; Shows players who are currently under suspension, including dates and reason.</li>' +
                '<li><strong>Dues Paid</strong> &mdash; Players whose dues are recorded as current.</li>' +
                '</ul>' +
                '<p>The Dues Paid report is built from the dues records (the same records the Prime Minister enters), not from a roster flag. It lists dues recorded for that kingdom or park, ignores revoked dues, and shows the latest <strong>Dues Through</strong> date per player. A player whose dues were recorded at another park or kingdom appears in that one\'s list, so check there before assuming someone has not paid.</p>' +
                '<h3>Does the Dues Paid Report Include Expired Dues?</h3>' +
                '<p>No. It lists only players whose dues are <strong>current</strong>: not revoked, and running through today or for life. A player whose dues have lapsed, or who has never paid, is simply not on it. To find lapsed players, compare it against the Player Roster. The table shows Kingdom, Park, Persona, <strong>Waivered</strong>, <strong>Suspended</strong>, <strong>Date Paid</strong>, <strong>Expires</strong> and <strong>Dues for Life</strong> (plus the Mundane column for officers with edit rights, see below). Open it from the kingdom\'s <strong>Reports</strong> tab and it covers the whole kingdom in one table, with <strong>Export CSV</strong> and <strong>Print</strong> at the top. Dues recorded for a principality are not counted in the parent kingdom\'s list.</p>' +
                '<h3>Export and Print by Report</h3>' +
                '<p>The roster reports (Player Roster, Active, Waivered, Unwaivered, Suspended, Dues Paid) and Voting Eligible all have <strong>Export CSV</strong> and <strong>Print</strong> buttons, and the export uses the columns currently showing. Reeve Qualified has them too. The Population Explorer has its own export; see its article.</p>' +
                '<h3>Recipe: Monthly Count for Your Monarch</h3>' +
                '<ol>' +
                '<li>Open your park\'s <strong>Reports</strong> tab and, under <strong>Attendance</strong>, choose <strong>Past Month</strong> (a kingdom Prime Minister uses the same link on the kingdom page). Use <strong>Previous</strong> to step back to an earlier period.</li>' +
                '<li>Read the stat cards. <strong>Unique Players</strong> counts each person once; the <strong>Sign-ins</strong> column counts every entry, so one person at four park days is 1 unique player and 4 sign-ins. Say which one you are quoting. For a Monarch asking &ldquo;how many people play here&rdquo;, quote Unique Players; for &ldquo;how busy are we&rdquo;, quote sign-ins.</li>' +
                '<li>The table has <strong>In-Person</strong>, <strong>Online</strong> and <strong>Total</strong> columns, so you can report either split. Visitors from other parks are included at the park they visited, and online sign-ins are included in Total.</li>' +
                '<li>Click <strong>Export CSV</strong> to email a spreadsheet, or <strong>Print</strong> for paper.</li>' +
                '</ol>' +
                '<p>For a custom month (a calendar month or a quarter), use the <strong>Park Attendance Explorer</strong> and group by month. Details are in the Park Attendance Explorer section above.</p>' +
                '<h3>Prime Minister Quick Tasks</h3>' +
                '<p>See the <a href="#help/prime-minister-guide" class="orkdoc-xref" data-doc="prime-minister-guide">Prime Minister Quick Guide</a> for a start-to-finish list of what a PM does in the ORK and which article covers each task.</p>' +

                '<h3>The Mundane Column</h3>' +
                '<p>Every roster variant (Player Roster, Waivered, Unwaivered, Dues Paid, and Suspended) shows a <strong>Mundane</strong> column with the player\'s real name to ORK administrators and to officers with edit rights over the kingdom or park being reported on. Everyone else does not see the column. A player who has restricted their mundane name shows &ldquo;Restricted&rdquo;. The <strong>Column Guide</strong> beside each roster lists the same columns, in the same order, as the table.</p>' +
                '<h3>Dues Expiry Reminders</h3>' +
                '<p>The Dues Paid report shows each player\'s <strong>Dues Through</strong> date. Players are also reminded directly: starting 30 days before their dues run out and for 30 days after they lapse, a logged-in player sees a banner such as &ldquo;Your dues expire in 12 days&rdquo; or &ldquo;Your dues lapsed 3 days ago&rdquo;, with a <strong>View my dues</strong> link and a suggestion to see their Prime Minister to renew. The same message appears as an alert on their own profile. Players with lifetime dues, or no dues on file, are not reminded. Dismissing the banner hides it for the rest of that sign-in session; it returns sooner if the dues date changes or the notice moves from expiring to lapsed. The profile alert is not dismissed with it.</p>'
            },
            {
              id: 'player-recruitment',
              officer: true,
              title: 'Player Recruitment',
              audience: 'officer',
              since: '3.5.9',
              related: ['park-new-players', 'attendance-roster-reports', 'attendance-reports', 'editing-profile'],
              body:'<h2>Player Recruitment</h2>' +
                '<p>The <strong>Player Recruitment</strong> report shows where your new players heard about Amtgard and how many of them stayed. It is built from the optional <strong>How did you find us?</strong> question asked when an account is created.</p>' +
                '<h3>The Question</h3>' +
                '<p>The question is on the self-registration form and in the <strong>Create Player</strong> window on the park page, the kingdom page and the Admin Dashboard. Nobody has to answer it. The choices are:</p>' +
                '<ul>' +
                '<li>Friend or family member invited me</li>' +
                '<li>Cross-gaming from a different LARP</li>' +
                '<li>Google search / official website</li>' +
                '<li>Social media (Facebook, Instagram, Reddit, etc.)</li>' +
                '<li>Walk-up at a local gathering</li>' +
                '<li>Demo or event at a convention, Renn fair, etc.</li>' +
                '<li>Saw a flyer, brochure, poster, etc.</li>' +
                '<li>Other / prefer not to say</li>' +
                '</ul>' +
                '<p>The player or an officer of their home park can add or change the answer later: click the pencil on the <strong>Player Details</strong> card and use <strong>Update Account</strong>. <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a> explains who can see it.</p>' +
                '<h3>Opening the Report</h3>' +
                '<ul>' +
                '<li><strong>Park or kingdom page</strong> &mdash; <strong>Reports</strong> tab, <strong>Players</strong> group, <strong>Player Recruitment</strong>.</li>' +
                '<li><strong>Admin Dashboard</strong> &mdash; choose it in the Reports list, then pick a kingdom.</li>' +
                '</ul>' +
                '<p>It is for officers only, because it lists individual players. You need edit access to the park or kingdom, which the Monarch, Regent and Prime Minister have. Kingdom officers can open it for their parks, and ORK administrators can open any. Anyone else does not get the link, and sees an <strong>Officers only</strong> message at its address.</p>' +
                '<h3>Filters</h3>' +
                '<p>Set the filters, then click <strong>Run report</strong>.</p>' +
                '<ul>' +
                '<li><strong>First sign-in from</strong> and <strong>Through</strong> &mdash; the dates in which players first signed in. It starts on the last 12 months and covers up to 5 years.</li>' +
                '<li><strong>Park</strong> &mdash; one park or all of them (kingdom report only).</li>' +
                '<li><strong>How they found us</strong> &mdash; one answer, or <strong>Not answered</strong>.</li>' +
                '<li><strong>Answers</strong> &mdash; <strong>All answers</strong>, or <strong>At registration only</strong>, which counts answers added or changed later as Not answered.</li>' +
                '<li><strong>Early award window</strong> &mdash; first 14, 30, 60 or 90 days, used by the early awards section.</li>' +
                '</ul>' +
                '<h3>Who Counts as a New Player</h3>' +
                '<p>Someone whose first sign-in anywhere in the ORK falls inside your dates. An account that has never signed in is not counted. Each player is listed under one park. If they signed in at several parks during your dates, that may not be the one they visited first. Later visits count wherever they happen, so a newcomer who moves to another park still counts as playing.</p>' +
                '<h3>Reading the Percentages</h3>' +
                '<ul>' +
                '<li><strong>n</strong> is how many players a percentage is based on.</li>' +
                '<li><strong>Too-new players are left out.</strong> Someone who started last week cannot have reached day 90, so they are not counted as lost. A dash means nobody has had enough time yet.</li>' +
                '<li><strong>Greyed out, &ldquo;too few&rdquo;</strong> means fewer than 10 players. One or two people swing that number too far to compare it.</li>' +
                '</ul>' +
                '<p>Open <strong>How this is counted</strong> under the filters for every definition.</p>' +
                '<h3>The Sections</h3>' +
                '<ul>' +
                '<li><strong>Cards at the top</strong> &mdash; <strong>New players</strong>; <strong>Source answered</strong>, split into at registration and added later; <strong>Came back</strong>, a second day of play within 30 days; and <strong>Still playing at day 90</strong>, a sign-in in the 30 days starting at day 90.</li>' +
                '<li><strong>Where they came from</strong> &mdash; each answer with its number of players, how many came back, how many were still playing at days 30, 90 and 180, and how many had dues recorded within 90 days.</li>' +
                '<li><strong>New players by month</strong> &mdash; when they started, colored by answer.</li>' +
                '<li><strong>Retention flow</strong> &mdash; follows players from first sign-in to day 180. Use <strong>Show</strong> to follow one answer. Each stage keeps only players still playing at the stage before, so its counts run lower than the table. <strong>Not back yet</strong> and <strong>too recent</strong> are not drop-offs.</li>' +
                '<li><strong>Return funnel</strong> &mdash; how many reached their 2nd, 3rd, 5th, 10th and 25th day of play within 180 days.</li>' +
                '<li><strong>Early awards and retention</strong> &mdash; players who got any award inside the window beside those who did not. Only players who still signed in on or after the window&rsquo;s last day are included, and days inside the window read <strong>in window</strong>.</li>' +
                '<li><strong>New players</strong> &mdash; the players themselves, with park, first and last sign-in, answer, sign-ins, first award and dues. A <strong>later</strong> tag marks an answer that was not given at registration. Click a persona to open the profile.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> To compare sources fairly, set <strong>Answers</strong> to <strong>At registration only</strong>. Answers added later mostly come from players who stayed, which makes their source look better than it is.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The early awards section shows a link, not a cause. Players who were going to stay anyway may also be the ones who get noticed early.</blockquote>' +
                '<h3>If Something Looks Off</h3>' +
                '<ul>' +
                '<li><strong>Mostly Not answered</strong> &mdash; accounts made before the question existed have no answer. Ask newer players and add it in Update Account.</li>' +
                '<li><strong>A new sign-in is missing</strong> &mdash; sign-ins can take about 5 minutes to appear. Changed answers show on the next run.</li>' +
                '<li><strong>No new players</strong> &mdash; try a wider date range or fewer filters.</li>' +
                '</ul>'
            },
            {
              id: 'award-specialty-reports',
              officer: true,
              title: 'Award & Specialty Reports',
              audience: 'officer',
              related: ['award-explorer', 'viewing-awards', 'recommendations-manager', 'reports-overview', 'becoming-a-reeve', 'tournaments-overview'],
              body:'<h2>Award &amp; Specialty Reports</h2>' +
                '<p>These reports cover awards, qualifications, and specialized data that officers and players frequently reference.</p>' +
                '<h3>Knights &amp; Masters Lists</h3>' +
                '<p>View all knighted or mastered players for a kingdom or park. Available as separate lists (Knights List, Masters List) or combined (Knights &amp; Masters). These reports are publicly accessible, so they can be opened without signing in. A custom title that is aliased to a knighthood or masterhood counts as that peerage.</p>' +
                '<h3>Ladder Grid</h3>' +
                '<p>A comprehensive matrix showing every player&rsquo;s current rank in each ladder award for a kingdom or park. Columns represent individual awards; rows represent players. This is the quickest way to see who is close to their next rank.</p>' +
                '<h3>Class Masters &amp; Paragons</h3>' +
                '<p>Lists players who have reached Master or Paragon status in any Amtgard class, based on accumulated credits.</p>' +
                '<h3>Custom Awards</h3>' +
                '<p>Shows awards that do not fall into standard ladder categories, such as kingdom-specific honors or special recognitions.</p>' +
                '<h3>Award Recommendations</h3>' +
                '<p>Lists the award recommendations that players and officers have submitted for the kingdom or park, to help monarchs prepare their award lists. You must be signed in. A kingdom can keep this report to its officers: the <strong>Recommendations</strong> link appears for everyone signed in only when the kingdom has made recommendations visible, and otherwise only for those who manage the kingdom (and ORK administrators). Recommendations are a list of requests, not a calculation of who has earned what.</p>' +
                '<p>The <strong>Last Seconded On</strong> column shows the date of the newest second on each recommendation, or <strong>N/A</strong> if nobody is seconding it. Click the heading to sort: recent dates show where support is still active, and N/A rows always stay at the bottom. A withdrawn second does not count, and editing the note on a second does not change its date. A new second can take up to five minutes to show. The column is included when you export or print the report.</p>' +
                '<h3>Knight and Paragon Beltline Explorers</h3>' +
                '<p>Two reports that draw who took whom, across generations of players. The <strong>Knight Beltline Explorer</strong> covers Squires, Men-at-Arms and Pages; the <strong>Paragon Beltline Explorer</strong> covers Apprentices. See <a href="#help/beltline-explorers" class="orkdoc-xref" data-doc="beltline-explorers">Beltline Explorers</a>.</p>' +
                '<h3>Reeve &amp; Corpora Qualified</h3>' +
                '<p>Lists players who currently hold a Reeve or Corpora qualification, meaning a passed qualification test that has not expired. It is not calculated from attendance or credits. Suspended players are left out, and each player\'s qualification has an expiry date, so a lapsed qualification drops off the list.</p>' +
                '<h4>Checking Whether Other Reeves Are Qualified</h4>' +
                '<p>Any signed-in player can check, not only officers. The Reeve Qualified report is a list of personas, not a calculation, and the kingdom or park link to it is in the <strong>Players</strong> group of the <strong>Reports</strong> tab once you are signed in. For one person, open their player profile: the <strong>Qualifications</strong> card shows <strong>Reeve</strong> as <strong>No</strong>, <strong>Until</strong> a date (green), <strong>Expired</strong> (red) or <strong>No end date</strong>. That card is visible to anyone viewing the profile, signed in or not. If a reeve you are checking is missing from the report, open their profile before assuming they are unqualified: a qualification entered by hand with no end date shows on the profile as <strong>No end date</strong> but is not on the report, which lists only qualifications with a date that has not passed. The report belongs to the player\'s home kingdom or park, so for a visiting reeve look at their home kingdom. To check at an event you are running, open the Reeve Qualified report for each reeve\'s home kingdom or park, or see <a href="#help/creating-tournament" class="orkdoc-xref" data-doc="creating-tournament">Creating a Tournament</a> and <a href="#help/tournaments-overview" class="orkdoc-xref" data-doc="tournaments-overview">Tournaments Overview</a>.</p>' +
                '<h3>Kingdom Officer Directory</h3>' +
                '<p>A consolidated list of all current park-level officers across an entire kingdom, making it easy to find contact points for any chapter.</p>' +
                '<h3>Other Specialty Reports</h3>' +
                '<ul>' +
                '<li><strong>Guild Report</strong> &mdash; Guild membership and activity data by kingdom or park.</li>' +
                '<li><strong>Heraldry Galleries</strong> &mdash; Browse uploaded heraldry images for players, parks, units, kingdoms, or events.</li>' +
                '<li><strong>Closest Parks</strong> &mdash; Find the nearest parks to a given location.</li>' +
                '</ul>'
            },
            {
              id: 'population-explorer',
              title: 'Population Explorer',
              audience: 'player',
              since: '3.5.7',
              related: ['award-explorer', 'reports-overview', 'attendance-reports', 'principalities'],
              body:'<h2>Population Explorer</h2>' +
                '<p>The <strong>Population Explorer</strong> lists the players of one kingdom or park who match rules you build, with the columns you choose. Use it to answer questions such as &ldquo;who has signed in at least six times in the last six months but has not paid dues?&rdquo; It shows personas only &mdash; no real names or email addresses, on screen or in the export.</p>' +
                '<h3>Where to Find It</h3>' +
                '<ol>' +
                '<li><strong>Log in</strong> &mdash; the report needs a signed-in account; any logged-in player can run it.</li>' +
                '<li><strong>Reports</strong> &mdash; open that tab on a kingdom or park profile.</li>' +
                '<li><strong>Population Explorer</strong> &mdash; choose it in the <strong>Players</strong> group.</li>' +
                '</ol>' +
                '<h3>Who Is Included</h3>' +
                '<ul>' +
                '<li>On a <strong>park</strong>, every player whose home park is that park, active or not.</li>' +
                '<li>On a <strong>kingdom</strong>, every player whose home kingdom is that kingdom, active or not. A kingdom\'s principalities are included only when the kingdom has turned on <strong>Include Principality in Statistics</strong>.</li>' +
                '<li>Legends (In Memoriam players) are left out unless a rule asks for them.</li>' +
                '</ul>' +
                '<h3>Building Rules</h3>' +
                '<p>In the <strong>Filters</strong> card, use <strong>+ Rule</strong> to add a condition and <strong>+ Group</strong> to nest conditions, with an AND/OR switch for each group. Rules are grouped by topic:</p>' +
                '<ul>' +
                '<li><strong>Activity</strong> &mdash; last sign-in date or days ago, player since, sign-ins in the last N months, total sign-ins, last class played, and classes played recently.</li>' +
                '<li><strong>Location</strong> &mdash; home kingdom, home park, and the park of the last sign-in.</li>' +
                '<li><strong>Status</strong> &mdash; dues paid, dues paid through, waivered, active, and Legend. Officers of the kingdom or park also get <strong>Suspended</strong> and <strong>Banned</strong>.</li>' +
                '<li><strong>Peerage</strong>, <strong>Awards</strong>, and <strong>Ladder Award Ranks</strong> &mdash; knighthoods, masterhoods, paragons, Squire / Page / Man-At-Arms / Apprentice held, specific awards, award counts, and ladder ranks.</li>' +
                '<li><strong>Qualifications</strong> &mdash; Reeve qualified and Corpora qualified.</li>' +
                '</ul>' +
                '<p>The <strong>Sign-ins counted</strong> switch (<strong>In-Person</strong>, <strong>Online</strong>, or <strong>All</strong>) applies to every sign-in rule and column. Pick columns in the <strong>Columns</strong> card (Persona is always shown), then press <strong>Run</strong>.</p>' +
                '<h3>Results, Export, and Sharing</h3>' +
                '<ul>' +
                '<li>The results table can be sorted, searched, and printed. Up to 5,000 matches are shown.</li>' +
                '<li><strong>Export</strong> downloads the results as an Excel file. It is available after a successful run.</li>' +
                '<li><strong>Copy link</strong> copies a link that carries your rules, columns, and scope (not the results). Anyone logged in who opens it sees the report run with the same settings.</li>' +
                '<li><strong>Help</strong> opens the full Population Explorer guide, including a reference for every rule.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Very broad searches can time out with &ldquo;This query took too long &mdash; narrow your filter.&rdquo; You can run one Population Explorer search at a time.</blockquote>' +
                '<h3>Reading the Counts</h3>' +
                '<ul>' +
                '<li>The list shows where a player belongs <em>now</em> (their home park and kingdom), not where they have played. For a park-by-park view of who actually showed up, use the Park Attendance Explorer (see <a href="#help/attendance-roster-reports" class="orkdoc-xref" data-doc="attendance-roster-reports">Attendance &amp; Roster Reports</a>).</li>' +
                '<li>A shared link carries your rules and scope but not the results, so it always runs against today\'s records. Two people opening the same link on different days can see different lists.</li>' +
                '<li>Dues rules read the recorded dues, the same records as the Dues Paid report. The Suspended and Banned rules can be used only by officers of that kingdom or park; other players are refused with a message that the filter needs officer access.</li>' +
                '<li>If a search reaches the 5,000-row limit, add rules or narrow the scope and run it again before using the count for a decision.</li>' +
                '</ul>'
            },
            {
              id: 'award-explorer',
              title: 'Award Explorer',
              audience: 'player',
              since: '3.5.7',
              related: ['population-explorer', 'award-specialty-reports', 'viewing-awards'],
              body:'<h2>Award Explorer</h2>' +
                '<p>The <strong>Award Explorer</strong> lists award grants, one row per award given, newest first &mdash; so a player with five awards appears five times. Where the <a href="#help/population-explorer" class="orkdoc-xref" data-doc="population-explorer">Population Explorer</a> lists <em>players</em>, the Award Explorer lists <em>awards</em>.</p>' +
                '<h3>Where to Find It</h3>' +
                '<ol>' +
                '<li><strong>Log in</strong> &mdash; award records are public, but this report is available only to signed-in members.</li>' +
                '<li><strong>Reports</strong> &mdash; open that tab on a kingdom or park profile.</li>' +
                '<li><strong>Award Explorer</strong> &mdash; choose it in the <strong>Awards</strong> group.</li>' +
                '</ol>' +
                '<h3>Searching</h3>' +
                '<ul>' +
                '<li>Opening it from a kingdom or park starts with a filter for players who belong there now. You can remove that filter to search everywhere. Nothing runs until you press <strong>Run</strong>.</li>' +
                '<li>The search box finds a recipient or an award by name.</li>' +
                '<li>The date window defaults to <strong>Last 12 months</strong>; choose <strong>Last 5 years</strong> or <strong>Everything</strong> to see older awards.</li>' +
                '<li><strong>Quick picks</strong> &mdash; <strong>Knights</strong>, <strong>Masterhoods</strong>, <strong>Paragons</strong>, <strong>Ladder awards</strong>, <strong>Titles</strong>, and <strong>Kingdom-level</strong> &mdash; replace your rules with a ready-made search and run it.</li>' +
                '<li>The <strong>Filters</strong> card builds rules about when an award was given, which award, where it was given, and who received or gave it.</li>' +
                '<li>Revoked awards and awards stripped from a player are left out unless you tick <strong>Include revoked awards</strong> or <strong>Include awards stripped from a player</strong>.</li>' +
                '</ul>' +
                '<h3>Reading the Results</h3>' +
                '<p>A plain-English sentence above the table summarizes the search. <strong>Recipient\'s park</strong> and <strong>Recipient\'s kingdom</strong> are where the player belongs today; <strong>Park it was given in</strong> and <strong>Kingdom it was given in</strong> are recorded on the award itself. <strong>Given by</strong> is the person recorded as giving the award, not whoever typed it in. Awards with no recorded date never match a date rule &mdash; use the <strong>Date is unknown</strong> rule to find them.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> The table has one row per award, not per player, and the default window is the last 12 months. Widen the date window before you quote a total, and if you reach the 5,000-row cap, narrow the search and run it again rather than relying on a partial list.</blockquote>' +
                '<h3>Export and Sharing</h3>' +
                '<ul>' +
                '<li><strong>CSV</strong> downloads every loaded row (up to 5,000), not just the current page.</li>' +
                '<li><strong>Copy link</strong> shares your filters, columns, and date range. Someone opening the link sees a banner explaining it is a shared filter, with a <strong>Start over with a blank report</strong> button.</li>' +
                '<li><strong>Help</strong> opens the full Award Explorer guide.</li>' +
                '</ul>'
            },
            {
              id: 'beltline-explorers',
              title: 'Beltline Explorers',
              audience: 'player',
              since: '3.5.9',
              related: ['my-beltline', 'award-specialty-reports', 'reports-overview'],
              body: '<h2>Beltline Explorers</h2>' +
                '<p>The Beltline Explorers draw the family tree of who took whom. There are two, and they work the same way:</p>' +
                '<ul>' +
                '<li><strong>Knight Beltline Explorer</strong> &mdash; Knights and their Squires, Men-at-Arms and Pages, on down the line. (This report used to be called Beltline Explorer.)</li>' +
                '<li><strong>Paragon Beltline Explorer</strong> &mdash; Paragons and their Apprentices.</li>' +
                '</ul>' +
                '<p>Apprentices are only in the Paragon report, and the other beltline titles are only in the Knight report.</p>' +
                '<h3>Where to Find Them</h3>' +
                '<p>Log in, open a kingdom&rsquo;s page, click the <strong>Reports</strong> tab, and look in the <strong>Awards</strong> group. Park pages do not have them.</p>' +
                '<h3>Exploring a Beltline</h3>' +
                '<ol>' +
                '<li>Choose someone under <strong>Select Knight</strong> or <strong>Select Paragon</strong>. The list holds the Knights or Paragons whose home is that kingdom. Principalities are included when the kingdom has turned on <strong>Include Principality in Statistics</strong>.</li>' +
                '<li>Read the <strong>Tree</strong>. It starts from the person at the top of the line, who may not be the person you picked, and works down. The person you picked is highlighted.</li>' +
                '<li>Click any persona to open that player&rsquo;s profile.</li>' +
                '<li>Click <strong>Table</strong> to see the same line as a list you can sort and search, with <strong>Persona</strong>, <strong>Title</strong>, <strong>Given By</strong> and <strong>Date</strong>.</li>' +
                '</ol>' +
                '<p>The tree crosses kingdom lines, so you may see people from other kingdoms in it. Each person shows their title and its date, and Knights or Paragons also show which knighthood or class.</p>' +
                '<h3>Reading It Correctly</h3>' +
                '<ul>' +
                '<li>If the same person gave someone two titles, such as Page and later Squire, the tree shows only the latest. The table lists both.</li>' +
                '<li>If someone was taken by more than one person, the climb to the top of the tree follows the highest title: Squire before Man-at-Arms before Page.</li>' +
                '<li><strong>Beltline Records</strong> at the top counts records across the whole game, not just this kingdom.</li>' +
                '<li>Associations that have ended, and requests nobody has confirmed yet, are not shown.</li>' +
                '<li>A write-in title such as Valkyrie-at-Arms appears under its own name, in the place of the rank it counts as.</li>' +
                '</ul>' +
                '<h3>Someone Is Missing or in the Wrong Place</h3>' +
                '<p>The reports are drawn from the titles on each player&rsquo;s profile and who is recorded as <strong>Given By</strong>. A title with no giver, or with the Monarch entered as the giver, cannot be placed under the right person.</p>' +
                '<ul>' +
                '<li><strong>The title was never recorded</strong> &mdash; either player can add it from <a href="#help/my-beltline" class="orkdoc-xref" data-doc="my-beltline">My Beltline</a>, and the other confirms it.</li>' +
                '<li><strong>The title is there but the giver is blank or wrong</strong> &mdash; ask an officer of the associate&rsquo;s park or kingdom to edit the title and set <strong>Given By</strong> to the person who took them (see <a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>).</li>' +
                '<li><strong>A Knight or Paragon is not in the list</strong> &mdash; check that the award is on their profile, and that this is their home kingdom.</li>' +
                '</ul>'
            },
            {
              id: 'voting-eligibility',
              officer: true,
              title: 'Voting Eligibility',
              audience: 'officer',
              related: ['how-attendance-works', 'waivers-dues', 'attendance-roster-reports'],
              body:'<h2>Voting Eligibility</h2>' +
                '<p>Many kingdoms hold elections for offices such as Monarch and Prime Minister, and those elections have rules about who is allowed to vote. The <strong>Voting Eligible Players</strong> report does the bookkeeping for you &mdash; it looks at every player\'s recent attendance, waiver, dues, and membership records and tells you, at a glance, who currently qualifies to vote.</p>' +
                '<h3>Where to Find It</h3>' +
                '<p>Open the <strong>Reports</strong> tab on a kingdom or park profile and look for <strong>Voting Eligible Players</strong>. The report exists only for kingdoms whose voting rules have been built into the ORK, and the <strong>Voting Eligible</strong> link appears only for those kingdoms. If you open the address for another kingdom, the report says that voting eligibility reporting has not been configured for it. Kingdoms cannot switch it on themselves; to have your kingdom\'s Corpora rules added, ask an ORK administrator.</p>' +
                '<h3>Is My Kingdom Set Up?</h3>' +
                '<p>Open your kingdom\'s <strong>Reports</strong> tab. If you see <strong>Voting Eligible</strong> in the <strong>Players</strong> group, your kingdom has voting rules. If you do not see it, it does not. There is no <em>Voting Eligible</em> switch for a Monarch or Prime Minister to turn on: the rules for each kingdom are written into the ORK itself, from that kingdom\'s Corpora, so adding or changing them is a software change made by the ORK team. Send your kingdom\'s voting rules (waiver, dues, attendance window and count, any membership length) to an ORK administrator and ask them to be added. The only voting-related setting a kingdom controls itself is <strong>Count Online Attendance</strong> (see Online Sign-ins below), and it appears in your kingdom administration settings only when voting rules exist.</p>' +
                '<h3>How to Ask an ORK Administrator</h3>' +
                '<p>Volunteers answer ORK questions on the Amtgard ORK Discord, usually in the help and troubleshooting channel. The invite is the <strong>Ask on the Amtgard ORK Discord</strong> button at the bottom of the Help window when a search finds nothing, and the Amtgard ORK Discord link in the ORK menu when you are signed in. See <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a>. The same route is used to ask for a cross-kingdom merge (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>).</p>' +
                '<p>Put these in your request:</p>' +
                '<ul>' +
                '<li>Your kingdom, your office, and your persona.</li>' +
                '<li>The voting rules from your Corpora, quoted: waiver, dues, the attendance window and how many sign-ins, whether sign-ins count kingdom-wide or only at the home park, any membership length, and whether online sign-ins count.</li>' +
                '<li>Which article or section of the Corpora they come from, so the volunteer can check the wording.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Do not post legal names, emails or anything about a minor in the public channel. Offer to share it privately instead. Replies come from volunteers and there is no promised turnaround, so ask well before an Althing rather than the week of.</blockquote>' +
                '<p>You must be signed in. Any signed-in account can open the report for a kingdom or park, and it lists personas only, not real names.</p>' +
                '<h3>Who Is Listed</h3>' +
                '<p>The report lists active players whose home is in the kingdom (or the park you opened it from) and whose home park is an active park. Legends (In Memoriam players) and inactive players are not listed. A <strong>suspended</strong> player is listed but is never marked eligible, whatever their waiver, dues, and attendance look like.</p>' +
                '<h3>How Eligibility Is Determined</h3>' +
                '<p>Each participating kingdom configures its own voting rules, so the exact requirements vary from kingdom to kingdom. In general, to be marked eligible a player must:</p>' +
                '<ul>' +
                '<li>Have a <strong>signed waiver</strong> on file.</li>' +
                '<li>Have <strong>current dues</strong>.</li>' +
                '<li>Meet a <strong>recent attendance requirement</strong> &mdash; a minimum number of sign-ins (or attendance weeks, days, or credits) within a set time window, counted either across the whole kingdom or just at the player\'s home park.</li>' +
                '<li>In some kingdoms, have been a <strong>chapter member for a minimum number of months</strong>.</li>' +
                '</ul>' +
                '<p>The exact thresholds and time window for your kingdom are always printed at the top of the report, so you never have to guess what the current rules are.</p>' +
                '<h3>Sign-ins Spread Across Months</h3>' +
                '<p>Some kingdoms also require the counted sign-ins to fall in more than one calendar month. Painted Skies, for example, asks for six sign-ins in the past six months, spread across at least two different months. For these kingdoms the report adds a <strong>Months</strong> column showing how many different calendar months a player\'s counted sign-ins fall in, marked against the number required.</p>' +
                '<p>Where a kingdom also sets a minimum age, the rules summary says so. The ORK does not hold birth dates, so officers must confirm age by hand.</p>' +
                '<h3>Online Sign-ins</h3>' +
                '<p>Each kingdom with voting rules has a <strong>Count Online Attendance</strong> setting in its kingdom administration settings. When it is off, sign-ins marked Online are not counted toward voting eligibility. Older sign-ins that were never marked are also left out if the event or park name contains the word &ldquo;Online&rdquo;. The report then states &ldquo;Online sign-ins are not counted (Kingdom setting)&rdquo; in its rules and adds an <strong>Online Excluded</strong> column showing how many of each player\'s sign-ins were set aside, so you can explain why a total looks lower than expected. That column is informational and does not change who is eligible beyond the exclusion itself.</p>' +
                '<p>The setting affects only voting eligibility. Active status, class credits, other reports, and attendance history still include online sign-ins.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If a player\'s total looks too low, check the <strong>Online Excluded</strong> column first. If your kingdom\'s bylaws count online play, ask a kingdom officer to review the Count Online Attendance setting.</blockquote>' +
                '<h3>Active Knights</h3>' +
                '<p>Kingdoms that grant Knights a vote can also flag <strong>Active Knights</strong>. A player is counted as an Active Knight when they are a Knight <em>and</em> meet a minimum total sign-in count during the same attendance window. The required number is shown in the report\'s rules summary.</p>' +
                '<h3>The Voting Badge on Player Profiles</h3>' +
                '<p>When a player belongs to a participating kingdom and currently qualifies, a <strong>Voting Eligible</strong> badge appears on their profile. The badge loads a moment after the rest of the profile, so it may pop in shortly after the page finishes drawing. In kingdoms that distinguish province-level from kingdom-level voting, the badge also notes which level the player is eligible for.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Eligibility is calculated live from current records. If a player expects the badge but does not see it, double-check that their waiver and dues are up to date and that they have enough recent sign-ins for the window shown at the top of the report.</blockquote>' +
                '<h3>What the Report Cannot Check</h3>' +
                '<ul>' +
                '<li><strong>Age.</strong> The ORK holds no birth dates, so a minimum-age rule is printed as a reminder and you confirm it by hand.</li>' +
                '<li><strong>How long a waiver has been on file.</strong> The ORK only knows whether a waiver is present, not when it was signed, so a rule such as &ldquo;waiver on file for six months&rdquo; is also a hand check.</li>' +
                '<li><strong>Anything outside the ORK.</strong> The report is a worksheet that follows your kingdom\'s rules as they were entered. For a close vote, compare it with your Corpora and keep a copy (Export CSV or Print).</li>' +
                '</ul>' +
                '<h3>Where the Numbers Come From</h3>' +
                '<ul>' +
                '<li><strong>Sign-ins</strong> are the attendance records in the window shown at the top of the report. Depending on the kingdom, they count as raw sign-ins, as separate calendar days, or as distinct attendance weeks. Some kingdoms count only sign-ins at the player\'s home park, and some count only park days rather than events.</li>' +
                '<li><strong>Dues</strong> come from the recorded dues for the kingdom: not revoked, and either running through today or for life. A few kingdoms accept holding an office instead of dues, or require dues at the home park itself. The rules summary says which.</li>' +
                '<li><strong>Membership length</strong> is the date the player joined their current park, or, in some kingdoms, their first sign-in in the kingdom. Moving parks can reset the first, which is why those kingdoms use the second.</li>' +
                '</ul>' +
                '<p>The table can be filtered and exported with <strong>Export CSV</strong> or <strong>Print</strong>.</p>' +
                '<h3>Principality Players</h3>' +
                '<p>The report lists players whose home kingdom is the kingdom you opened it for. Players whose home is a principality belong to that principality\'s own list, not the parent kingdom\'s, and dues recorded for a principality are not counted toward the parent kingdom. The <strong>Include Principality in Statistics</strong> setting does not change this; it affects statistics and other reports, not voting eligibility. Whether principality members vote at your Althing is a matter for your Corpora, not something the ORK decides.</p>' +
                '<h3>Exporting, Printing and Timing</h3>' +
                '<ol>' +
                '<li>Open <strong>Reports</strong> &rarr; <strong>Voting Eligible</strong> for your kingdom (or a single park).</li>' +
                '<li>Use the table filters if you only want eligible players.</li>' +
                '<li>Click <strong>Export CSV</strong> for a spreadsheet, or <strong>Print</strong> for paper. Both use the columns currently showing.</li>' +
                '</ol>' +
                '<p>The report is <strong>live</strong>. It is recalculated from the current records every time you open it and is never frozen to a date, so a copy you saved last week will not match today\'s page. The ORK keeps no history of past voting lists; if you need a record of who was eligible when the roll was called, export or print it that day and keep the file.</p>' +
                '<h3>Someone Looks Wrongly Ineligible</h3>' +
                '<p>Because the list is live, a fix made in the ORK shows up the next time you reload the report. Work through these in order:</p>' +
                '<ol>' +
                '<li><strong>Suspended?</strong> A suspended player is never eligible. Check the <strong>Suspended</strong> report.</li>' +
                '<li><strong>Waiver.</strong> Open the player\'s profile: the badge must say <strong>Waivered</strong>. A park officer adds it (see <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</li>' +
                '<li><strong>Dues.</strong> Open the Dues card or history. The entry must not be revoked and must run through today (or be for life). Dues recorded at another kingdom do not count here. If the dues date was entered wrong, revoke the entry and add a correct one. Some kingdoms require dues at the home park itself.</li>' +
                '<li><strong>Sign-ins.</strong> Compare the player\'s count against the window printed at the top of the report. Sign-ins at another kingdom may not count, depending on your rules. Check the <strong>Online Excluded</strong> column if your kingdom leaves online sign-ins out. Missing sign-ins can be added by the park officer who has edit access to that park\'s attendance.</li>' +
                '<li><strong>Home park or membership length.</strong> The player must be listed under the right home park, and in some kingdoms must have been a member long enough.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Only the ORK team can change the rules themselves, so if the rules (not the player\'s records) seem wrong, the night before an Althing is too late to change them. Settle any close cases by hand under your Corpora.</blockquote>'
            },
            {
              id: 'inactivity-reports',
              officer: true,
              title: 'Inactive Parks & Kingdoms',
              audience: 'admin',
              related: ['park-activity', 'admin-dashboard', 'reports-overview'],
              body:'<h2>Inactive Parks &amp; Kingdoms</h2>' +
                '<p>These administrative reports help you keep an eye on chapters that have wound down. They list parks, kingdoms, and principalities that have been marked <strong>Retired</strong>, so you can review which groups are no longer active and when they last recorded attendance.</p>' +
                '<h3>Inactive Parks</h3>' +
                '<p>Lists every park with a Retired status. You can view all retired parks across the system or filter the list down to a single kingdom. Each row shows the park\'s kingdom, its type, the date of its <strong>last recorded attendance</strong> (or &ldquo;Never&rdquo; if a park never logged any), and when the record was last modified. The summary at the top counts how many parks are listed, how many kingdoms they span, and how many never recorded any attendance.</p>' +
                '<h3>Inactive Kingdoms &amp; Principalities</h3>' +
                '<p>Lists every kingdom and principality with a Retired status, along with each one\'s parent kingdom (for principalities), its last recorded attendance, and its last-modified date. The summary separates the count of inactive kingdoms from inactive principalities.</p>' +
                '<h3>Exporting</h3>' +
                '<p>Both reports include an <strong>Export CSV</strong> button so you can pull the list into a spreadsheet, and a <strong>Print</strong> option for a clean paper copy.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> A park or kingdom appears here because someone set its status to Retired. If an active group shows up by mistake, correct its status from its profile and it will drop off the list. For a park, a kingdom officer opens the park&rsquo;s edit window from the kingdom page and ticks <strong>Active (uncheck to mark Retired)</strong>.</blockquote>' +
                '<h3>What Makes a Park Retired</h3>' +
                '<p>A park is Retired only when someone sets it so; there is no automatic attendance threshold in the ORK that retires a park or marks it &ldquo;at risk&rdquo;. A kingdom officer with Edit access retires or restores a park by unticking or ticking <strong>Active</strong> in the park&rsquo;s edit window on the kingdom page. A kingdom-level <strong>Active Status</strong> button under Operations is only for ORK Administrators and affects the whole kingdom, not a park.</p>' +
                '<p>These two reports list only groups already retired, so they are not an early warning. For parks that may be slowing down, kingdom officers should use the <a href="#help/park-activity" class="orkdoc-xref" data-doc="park-activity">Park Activity Report</a>. These reports themselves are for ORK Administrators only.</p>' +
                '<h3>Using the Reports</h3>' +
                '<ul>' +
                '<li>Both reports are for ORK Administrators only; anyone else who opens them is sent back to the Admin Dashboard.</li>' +
                '<li>Open them from <strong>Inactive Parks</strong> and <strong>Inactive Kingdoms</strong> on the Admin Dashboard action cards.</li>' +
                '<li>A park that shows a recent last-attendance date but is marked Retired may have been retired by mistake, or may have restarted. Ask the kingdom officers before changing anything.</li>' +
                '<li>Retiring or restoring a kingdom is an administrator action that affects every user of that kingdom. Do it only on an official decision from that kingdom, and note it in the admin log.</li>' +
                '</ul>'
            },
            {
              id: 'park-activity',
              officer: true,
              title: 'Park Activity Report',
              audience: 'officer',
              since: '3.5.7',
              related: ['inactivity-reports', 'admin-dashboard', 'attendance-roster-reports'],
              body:'<h2>Park Activity Report</h2>' +
                '<p>The <strong>Park Activity</strong> report lists every active park with its most recent attendance and its sign-in totals over a chosen window. It is a quick way to spot chapters that have gone quiet before they need to be retired (see <a href="#help/inactivity-reports" class="orkdoc-xref" data-doc="inactivity-reports">Inactive Parks &amp; Kingdoms</a>).</p>' +
                '<h3>Who Can Use It</h3>' +
                '<ul>' +
                '<li><strong>ORK Administrators</strong> open it from the <strong>Reports</strong> list on the Admin Dashboard and can view any kingdom, or <strong>All Kingdoms</strong> at once.</li>' +
                '<li><strong>Kingdom officers</strong> with edit rights over their kingdom can also run it, limited to their own kingdom. Anyone else who opens the address is sent back to the Admin page.</li>' +
                '</ul>' +
                '<h3>Opening It as a Kingdom Officer</h3>' +
                '<p>The only menu link to this report is on the Admin Dashboard, which is for ORK Administrators. Kingdom officers do not see a link, but the report itself is open to them. To reach it, type the address into your browser, replacing <code>123</code> with your kingdom\'s number (it is the number in your kingdom page\'s address):</p>' +
                '<p><code>index.php?Route=Admin/parkactivity&amp;KingdomId=123</code></p>' +
                '<p>Finding your number: open your kingdom\'s page from the ORK and look at the address bar. It ends in the kingdom number, for example <code>index.php?Route=Kingdom/profile/123</code> (some links show it as <code>Kingdom/index/123</code>). Use that number as KingdomId. The finished address is your ORK\'s web address, then <code>/</code>, then the line above, so it looks like <code>https://your-ork-address/index.php?Route=Admin/parkactivity&amp;KingdomId=123</code>. The ORK\'s web address is whatever you already type to reach the ORK.</p>' +
                '<p>Put that after the ORK\'s web address and bookmark it. If you leave out <code>KingdomId</code>, the ORK uses the kingdom you last opened while signed in. If you are sent back to the Admin page instead, your account does not have edit rights over that kingdom (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>).</p>' +
                '<h3>Options</h3>' +
                '<ul>' +
                '<li><strong>Kingdom</strong> &mdash; which kingdom to report on (administrators only). For a kingdom with principalities, principality parks are included only when the kingdom has turned on <strong>Include Principality in Statistics</strong>.</li>' +
                '<li><strong>Window</strong> &mdash; Last 12 months, Last 24 months (the default), Last 36 months, or Last 5 years.</li>' +
                '<li><strong>Include retired parks</strong> &mdash; also list parks marked Retired.</li>' +
                '</ul>' +
                '<p>Press <strong>Run Report</strong> to apply your choices.</p>' +
                '<h3>What It Shows</h3>' +
                '<p>Summary cards count the parks listed, total attendances in the window, parks <strong>Quiet &gt; 90 Days</strong>, and parks with <strong>No Attendance Ever</strong>. The table shows each park\'s kingdom, type, <strong>Last Attendance</strong>, <strong>Days Inactive</strong>, <strong>Sign-in Days</strong>, <strong>Attendances</strong>, and <strong>Players</strong> for the window. Use <strong>Export CSV</strong> or <strong>Print</strong> to take the list elsewhere.</p>' +
                '<h3>How to Read the Numbers</h3>' +
                '<ul>' +
                '<li><strong>Last Attendance</strong> is the most recent sign-in ever recorded at the park, not just within the window. <strong>Days Inactive</strong> counts from that date to today.</li>' +
                '<li><strong>Sign-in Days</strong> is how many different dates had at least one sign-in, <strong>Attendances</strong> is every sign-in, and <strong>Players</strong> is how many different people signed in. The last three cover only the window you chose.</li>' +
                '<li>All sign-ins count, online ones included. The kingdom\'s Count Online Attendance setting does not apply here.</li>' +
                '<li>Sign-ins are counted by the park where they were recorded, so visitors count for the park they visited rather than their home park.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> A park that holds its day in person but forgets to enter attendance looks the same as a dead park. Before retiring a chapter, ask its officers whether sign-ins are being entered.</blockquote>'
            },
            {
              id: 'prime-minister-guide',
              officer: true,
              title: 'Prime Minister Quick Guide',
              audience: 'officer',
              related: ['waivers-dues', 'attendance-roster-reports', 'voting-eligibility', 'park-activity', 'player-merge', 'surveys-running', 'bonus-credits-managing'],
              body:'<h2>Prime Minister Quick Guide</h2>' +
                '<p>The Prime Minister (PM) is the officer who keeps a park or kingdom\'s records straight: dues, waivers, attendance, and the lists built from them. This page puts the usual jobs in order and points to the article that explains each. What you can do depends on your office; ask your Monarch if a button is missing, and see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>.</p>' +
                '<h3>Your First Week as a Newly Seated PM</h3>' +
                '<ol>' +
                '<li><strong>Confirm you were seated.</strong> Ask the outgoing officer or your Monarch to seat you with the pencil icon next to Officers on the kingdom page. Seating a Prime Minister gives you Create access to the kingdom. See <a href="#help/new-monarch-start-here" class="orkdoc-xref" data-doc="new-monarch-start-here">Start Here: New Monarch</a> and <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>.</li>' +
                '<li><strong>Check it worked.</strong> Open the kingdom page and look for the <strong>Admin</strong> button and, in its menu, Roles &amp; Permissions. If they are missing, ask your Monarch to check the seating before you do anything else.</li>' +
                '<li><strong>Read what the Admin modal controls</strong> and leave the Operations panel alone (Reset Waivers cannot be undone). See <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a>.</li>' +
                '<li><strong>Check whether your kingdom has a Voting Eligible report.</strong> Open the kingdom <strong>Reports</strong> tab and look for Voting Eligible in the Players group. If it is missing, see Is My Kingdom Set Up? in <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a> for how to ask for it.</li>' +
                '<li><strong>If your kingdom has principalities,</strong> remember that their players and dues are listed under the principality, not in your kingdom lists. See <a href="#help/principalities" class="orkdoc-xref" data-doc="principalities">Principalities</a>. Ask your Monarch who handles principality records.</li>' +
                '</ol>' +
                '<h3>Every Park Day or Week</h3>' +
                '<ol>' +
                '<li><strong>Enter attendance</strong> from the sign-in sheet. See <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>.</li>' +
                '<li><strong>Get new players started</strong> and mark their waiver. See <a href="#help/park-new-players" class="orkdoc-xref" data-doc="park-new-players">Getting a New Player Started</a>.</li>' +
                '<li><strong>Record dues</strong> when someone pays: open the profile, click the pencil on the Dues card, and add the entry. See <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>.</li>' +
                '</ol>' +
                '<h3>Monthly</h3>' +
                '<ol>' +
                '<li><strong>Monthly count for the Monarch</strong>: see the recipe in <a href="#help/attendance-roster-reports" class="orkdoc-xref" data-doc="attendance-roster-reports">Attendance &amp; Roster Reports</a>.</li>' +
                '<li><strong>Who is lapsing</strong>: the Dues Paid report lists current dues only, so compare it with the roster. Same article.</li>' +
                '<li><strong>Clean up duplicates</strong> with <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>. Merging is permanent.</li>' +
                '<li><strong>Quiet parks</strong> (kingdom level): <a href="#help/park-activity" class="orkdoc-xref" data-doc="park-activity">Park Activity Report</a>.</li>' +
                '</ol>' +
                '<h3>Before an Althing or Election</h3>' +
                '<ol>' +
                '<li>Check that your kingdom has a <strong>Voting Eligible</strong> report, and export it on the day. See <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a>.</li>' +
                '<li>Fix wrongly ineligible players with the waiver, dues and sign-in checklist in that article.</li>' +
                '</ol>' +
                '<h3>Surveys and Credits</h3>' +
                '<ul>' +
                '<li><a href="#help/surveys-running" class="orkdoc-xref" data-doc="surveys-running">Opening, Closing &amp; Sharing Surveys</a></li>' +
                '<li><a href="#help/bonus-credits-managing" class="orkdoc-xref" data-doc="bonus-credits-managing">Managing Bonus Credits</a></li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The ORK has no single Prime Minister screen. Each job above lives in its own place (a player profile, the Reports tab, the Players menu), so this page is a map, not a screen in the ORK.</blockquote>'
            }
          ]
        },
        {
          id: 'administration',
          officer: true,
          title: 'Administration',
          icon: 'fas fa-cogs',
          articles: [
            {
              id: 'admin-dashboard',
              officer: true,
              title: 'Admin Dashboard',
              audience: 'admin',
              related: ['admin-guide', 'permissions', 'audit-log', 'server-health'],
              body:'<h2>Admin Dashboard</h2>' +
                '<p>The Admin Dashboard (<strong>ORK Administration</strong>) is the system control panel for ORK Administrators. It gives a high-level overview of activity across the whole ORK and links to every global tool.</p>' +
                '<h3>What the Dashboard Shows</h3>' +
                '<ul>' +
                '<li><strong>Headline cards</strong> &mdash; Awards This Year, Attendance This Year, Active Players (1yr), and Recommendations This Year, each compared with last year.</li>' +
                '<li><strong>Kingdom Overview</strong> &mdash; A table of every active kingdom with recent attendance and player counts, with an In-Person / Online / All switch.</li>' +
                '<li><strong>Action cards</strong> &mdash; Kingdoms (Create Kingdom, Create Park, Inactive Kingdoms), Players (Create Player, Move Player, Merge Players, Bonus Credits), Parks (Transfer Park, Migrate Park Members, Inactive Parks), and Units &amp; Authorization (Merge Units, Global Permissions).</li>' +
                '<li><strong>Reports</strong> &mdash; Kingdom Officer Directory, Suspended Players, Knights &amp; Masters, Kingdom-level Awards, Class Masters / Paragons, Companies &amp; Households, Top Parks by Attendance, Park Activity, New Player Attendance, Player Recruitment, Audit Log, Server Health, State of Amtgard Report, Release Feature Utilization, and Surveys.</li>' +
                '<li><strong>Quick Links</strong> &mdash; Source Code, Global Permissions, and the Administrator Guide.</li>' +
                '</ul>' +
                '<h3>Cached Figures</h3>' +
                '<p>The headline cards and the Kingdom Overview take a while to calculate, so the dashboard keeps them for up to 12 hours. A line above the cards reads <strong>Figures as of</strong> followed by the time they were calculated. Click <strong>Refresh stats</strong> to recompute them now; it takes a few seconds.</p>' +
                '<h3>Tools That Cannot Be Undone</h3>' +
                '<p>Several action cards change many records at once. Read each window&rsquo;s warning, and agree the change with the affected officers first:</p>' +
                '<ul>' +
                '<li><strong>Merge Players</strong> &mdash; deletes the <strong>Player to Remove</strong> and folds their records into the <strong>Player to Keep</strong>. There is no un-merge (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>).</li>' +
                '<li><strong>Transfer Park</strong> &mdash; moves a park, and all of its players, to another kingdom. You review a summary first. If the park&rsquo;s abbreviation is already used in the destination kingdom, you must enter a <strong>New Abbreviation</strong>.</li>' +
                '<li><strong>Migrate Park Members</strong> &mdash; moves every member of a <strong>Source Park</strong> into a <strong>Destination Park</strong>, and deletes the source park&rsquo;s officer roles and park-level permission grants. The window says this cannot be undone.</li>' +
                '<li><strong>Merge Units</strong> &mdash; combines two units into one.</li>' +
                '<li><strong>Move Player</strong> &mdash; not destructive, but it changes a player&rsquo;s park (and kingdom) and resets their waiver setting; see <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a>.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Admin tools work on any kingdom, so a mistake can reach players who never asked you for anything. Only act on a request from that kingdom&rsquo;s officers or the player concerned, and note what you changed and why. If something goes wrong mid-way, stop and ask the other admins rather than trying to repair it with more changes.</blockquote>' +
                '<h3>What Local Officers Can and Cannot Fix</h3>' +
                '<p>Many requests that reach an administrator belong to a park or kingdom officer. Point the person to them, and show them how, when the request is one of these:</p>' +
                '<ul>' +
                '<li>Entering or fixing attendance, awards, dues, and waivers &mdash; park and kingdom officers.</li>' +
                '<li>Moving a player between parks, merging two players in the same park or kingdom, suspensions &mdash; park or kingdom officers with the right access (see <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a>).</li>' +
                '<li>Handing out officer access &mdash; the kingdom or park&rsquo;s own Roles &amp; Permissions.</li>' +
                '<li>A player locked out in person &mdash; an officer can use the Account Helper (see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>).</li>' +
                '</ul>' +
                '<p>Admin-only work includes creating, retiring, and restoring kingdoms, transferring parks between kingdoms, bans, global permissions, and merging players across kingdoms.</p>' +
                '<h3>Who Can Access It</h3>' +
                '<p>The Admin Dashboard is for <strong>ORK Administrators</strong> only. Anyone else who opens it is returned to the home page. Kingdom and park officers manage their own areas from the <strong>Admin</strong> button and <strong>Admin</strong> tab on their kingdom or park profile instead (see <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a> and <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>).</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> New administrators should read the <strong>Administrator Guide</strong> first &mdash; see <a href="#help/admin-guide" class="orkdoc-xref" data-doc="admin-guide">ORK Administrator Guide</a>.</blockquote>'
            },
            {
              id: 'player-admin',
              officer: true,
              title: 'Player Administration',
              audience: 'officer',
              related: ['player-merge', 'permissions', 'managing-park', 'audit-log'],
              body:'<h2>Player Administration</h2>' +
                '<p>Officers with the appropriate authorization can create, edit, and manage player accounts. What you can do depends on your office, so this page also says who can do each thing and when to hand a job to an ORK Administrator instead.</p>' +
                '<h3>Who Can Do What</h3>' +
                '<ul>' +
                '<li><strong>Create a player</strong> &mdash; park officers with <strong>Create</strong> access to the player&rsquo;s home park, kingdom officers with Create access to the kingdom, and ORK Administrators.</li>' +
                '<li><strong>Move a player</strong> &mdash; an officer with <strong>Create</strong> access to <em>either</em> the park the player is leaving or the park they are joining (a kingdom officer with Create access covers the parks in their kingdom). A Legend can only be moved by an ORK Administrator.</li>' +
                '<li><strong>Merge two players</strong> &mdash; see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>. Players in two different kingdoms can only be merged by an ORK Administrator.</li>' +
                '<li><strong>Suspend or lift a suspension</strong> &mdash; kingdom officers (Edit access or higher) for the player&rsquo;s kingdom, and ORK Administrators. Park officers cannot suspend.</li>' +
                '<li><strong>Ban or unban</strong> &mdash; ORK Administrators only.</li>' +
                '<li><strong>Edit a player&rsquo;s record</strong> &mdash; officers with Edit access over the player&rsquo;s park or kingdom, plus ORK Administrators. Fields in the <strong>Administrative</strong> section of the Update Account window (status, waiver, member-since and player-since dates) are only shown to people with that access.</li>' +
                '</ul>' +
                '<h3>Creating a Player</h3>' +
                '<p><strong>Step 1: search before you add.</strong> Use the player search for the persona, a variation of it, and the legal name (if you may see it); a returning player may already be in another park or kingdom. If you find them, do not create a second record. Check whether they really belong to your park now: if they have changed home parks, use Move Player; if they are only visiting, leave their home park alone and just record their attendance (see the Visitors section of Recording Attendance). To tell whether two records are the same person, compare persona, home park, attendance history and awards, and ask the player or an officer who knows them; a similar persona alone is not proof. If you create a duplicate by mistake, see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>.</p>' +
                '<p>ORK Administrators use <strong>Create Player</strong> on the Admin Dashboard; officers with Create access to a park can also add players to that park. Check the player is not already in the ORK first (see <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a>) &mdash; duplicates are the main reason merges are needed. The Create Player window asks for:</p>' +
                '<ul>' +
                '<li><strong>Home Park</strong> (required) &mdash; search for the park. You need Create access to it.</li>' +
                '<li><strong>Persona</strong> (required) &mdash; the player&rsquo;s Amtgard character name.</li>' +
                '<li><strong>Email</strong> &mdash; used for password resets. Use an address the player actually reads.</li>' +
                '<li><strong>Given Name</strong> and <strong>Surname</strong> &mdash; the player&rsquo;s legal (mundane) name.</li>' +
                '<li><strong>Username</strong> (required) &mdash; at least 4 characters. If it is already taken, the ORK adjusts it to make it unique, so tell the player the username that was actually saved.</li>' +
                '<li><strong>Password</strong> (optional) &mdash; an initial password. Tell the player to change it after first login.</li>' +
                '<li><strong>How did you find us?</strong> (optional) &mdash; ask the player and pick their answer. Leave it on <strong>Not asked</strong> if you did not ask. It feeds the <a href="#help/player-recruitment" class="orkdoc-xref" data-doc="player-recruitment">Player Recruitment</a> report.</li>' +
                '<li><strong>Restrict Mundane Name Visibility</strong> &mdash; hide the player&rsquo;s legal name from searches and public displays. Turn this on if the player asks, or if they are a minor.</li>' +
                '<li><strong>Waivered</strong> &mdash; whether a signed waiver is on file.</li>' +
                '</ul>' +
                '<p>Heraldry and a scanned waiver are added afterwards from the player&rsquo;s profile (see <a href="#help/heraldry" class="orkdoc-xref" data-doc="heraldry">Heraldry &amp; Images</a> and <a href="#help/waivers-dues" class="orkdoc-xref" data-doc="waivers-dues">Waivers &amp; Dues</a>).</p>' +
                '<h3>Merging Duplicate Players</h3>' +
                '<p>If a player has two accounts, you can merge them by choosing a <strong>Player to Keep</strong> and a <strong>Player to Remove</strong>. The removed account&rsquo;s attendance, awards, officer roles, unit memberships, and notes move to the kept account, and the removed account is deleted. For the full steps, who can merge, and what is lost, see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Merging players is permanent and cannot be reversed. Verify both accounts carefully before proceeding.</blockquote>' +
                '<h3>Moving Players Between Parks</h3>' +
                '<p>To change a player&rsquo;s home park, use <strong>Move Player</strong>. You will find it in the <strong>Update Account</strong> window on the player&rsquo;s profile, in the Players menu on the park and kingdom pages, and on the Admin Dashboard. Search for the player and the destination park and confirm. The player&rsquo;s awards and attendance history are untouched; only their home park (and, for a move to another kingdom, their kingdom) changes.</p>' +
                '<ul>' +
                '<li>An officer of <em>either</em> park can do the move &mdash; the park losing the player or the park receiving them. Whoever makes the move is recorded in the Audit Log.</li>' +
                '<li>Moving a player to a park in another kingdom moves them to that kingdom as well. If the two kingdoms have not agreed, talk to the kingdom officers first.</li>' +
                '<li>The move sets <strong>Park Member Since</strong> to the day of the move and resets the <strong>Waiver</strong> setting to <strong>No Waiver</strong>. After a move, open <strong>Update Account</strong> and set the waiver and member-since date back if they should carry over.</li>' +
                '<li>Legends (players marked In Memoriam) can only be moved by an ORK Administrator.</li>' +
                '</ul>' +
                '<h3>Move Player and &ldquo;Claim Player&rdquo;</h3>' +
                '<p>The ORK has a <strong>Move Player</strong> action, but no &ldquo;Claim Player&rdquo; button for players. (<strong>Claim Park</strong>, on a kingdom page, is something different: it is how a group asks to take over a park.) Players cannot move themselves; ask an officer of your new park, your old park, or either kingdom to do it. They need Create access at one of the two parks. If you have two records, ask for a merge instead.</p>' +
                '<h3>Changing Kingdoms: What Goes With You</h3>' +
                '<p>Your awards and attendance history are untouched by a move, so you do not hand anything to your old kingdom. Only your home park and kingdom change. Be aware that the move resets your waiver to No Waiver and Park Member Since to the day of the move. The move changes only your home park, kingdom, member-since date, and waiver. It does not remove an officer seat or a Roles &amp; Permissions grant you held in your old kingdom, and it does not grant you anything in the new one. So if you held an office or extra access, ask your old kingdom to vacate it, and ask the new one for anything you need. Awards you were given keep the award record they were given under; how another kingdom displays or counts a kingdom-specific award name is that kingdom&rsquo;s own business, so ask its officers if it matters to you.</p>' +
                '<h3>Suspending a Player</h3>' +
                '<p>A suspension records that a player is not in good standing. Kingdom officers and ORK Administrators manage suspensions from the kingdom&rsquo;s <strong>Suspended Players</strong> report (open it from the kingdom page&rsquo;s Reports menu). The report has a <strong>Suspend Player</strong> button, and each row has links to edit or remove that suspension. The window asks for:</p>' +
                '<ul>' +
                '<li><strong>Player</strong> and <strong>Suspended By</strong> &mdash; who is suspended and who made the decision. The person recorded may differ from the officer typing it in.</li>' +
                '<li><strong>Suspended From</strong> (required) and <strong>Suspended Until</strong> &mdash; the dates, or tick <strong>Indefinite</strong> for no end date.</li>' +
                '<li><strong>Public comment</strong> &mdash; a reason, up to 100 characters. It is visible to everyone, so keep legal names and sensitive detail out of it.</li>' +
                '<li><strong>Suspension propagates to all Kingdoms</strong> &mdash; tick this if the suspension should apply everywhere rather than only in the player&rsquo;s own kingdom.</li>' +
                '</ul>' +
                '<p>A suspension with an end date lifts on its own once that date has passed. An officer with the right access can also remove it early with the remove link on the report, after a confirmation. While a player is suspended they cannot sign in, and the profile shows a red Suspended badge with the dates and comment. A suspension also stops them from using an Account Helper recovery code to sign in.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Record a suspension only when the people entitled to decide it have decided. The ORK records the decision; it does not make it. If you are unsure, ask your kingdom officers or an ORK Administrator before acting.</blockquote>' +
                '<h3>Banning a Player</h3>' +
                '<p>A ban blocks a player from logging in and has no end date. Only ORK Administrators can set or lift one, and it is not a button on the dashboard cards, so if a ban is needed, contact an administrator (see <a href="#help/admin-guide" class="orkdoc-xref" data-doc="admin-guide">ORK Administrator Guide</a>) rather than trying to do it yourself. Bans are for situations officers have already decided on through their own processes.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> A ban blocks the player from logging in until an administrator lifts it; it never ends on its own.</blockquote>' +
                '<h3>When to Stop and Ask an ORK Administrator</h3>' +
                '<p>Some jobs are beyond what park and kingdom officers can do. Ask an administrator for:</p>' +
                '<ul>' +
                '<li>Merging two players who are in different kingdoms, or any merge that involves a Legend.</li>' +
                '<li>Moving a Legend, banning or unbanning a player, or transferring a park to another kingdom.</li>' +
                '<li>An account that is locked out when the email on file is no longer valid <em>and</em> no officer can reach the player in person (in person, an officer can use the Account Helper &mdash; see <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a>).</li>' +
                '<li>Anything that looks like someone else has used an account or an officer login.</li>' +
                '</ul>' +
                '<p>Contact the admins through the ORK Discord server (the <strong>Amtgard ORK Discord</strong> link in the ORK menu when you are signed in), usually in the help and troubleshooting channel. When you ask, give the persona, park, and what you need changed. Do not post legal names, emails, or anything about a minor in a public channel &mdash; offer to share it privately instead.</p>' +
                '<h3>Privacy</h3>' +
                '<p>A player&rsquo;s legal name and email are private. With <strong>Restrict Mundane Name Visibility</strong> on, only kingdom officers and ORK Administrators can see them (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>). Look only at what you need for the task, and never paste them into public chats or screenshots. For players under 18, keep their legal details to a minimum and turn on Restrict Mundane Name Visibility.</p>'
            },
            {
              id: 'permissions',
              officer: true,
              title: 'Permissions & Authorization',
              audience: 'officer',
              related: ['admin-guide', 'kingdom-admin', 'audit-log', 'player-admin'],
              body:'<h2>Permissions &amp; Authorization</h2>' +
                '<p>The ORK uses a three-part authorization model to control who can do what. Understanding this model helps officers and administrators manage access effectively.</p>' +
                '<h3>The Three Parts</h3>' +
                '<ul>' +
                '<li><strong>Type</strong> &mdash; The kind of entity the authorization applies to: Kingdom, Park, Event, Unit, or Admin (system-wide).</li>' +
                '<li><strong>ID</strong> &mdash; Which specific entity the authorization is for (for example, a particular kingdom or park). For Admin-level authorization, no specific ID is needed.</li>' +
                '<li><strong>Role</strong> &mdash; The level of access granted:' +
                '<ul>' +
                '<li><strong>Create</strong> &mdash; Full management rights. At a park, this includes adding and moving players, editing park settings, entering awards, and granting or revoking other people&rsquo;s permissions there.</li>' +
                '<li><strong>Edit</strong> &mdash; Working rights. Can track attendance (add and remove), edit player records, plan courts and print scrolls, but does not see the park&rsquo;s player-admin buttons (Create Player, Move Player, Enter Awards on the park page) and cannot grant permissions to others.</li>' +
                '<li><strong>Admin</strong> &mdash; System-wide override. Grants access to all ORK functions regardless of entity.</li>' +
                '</ul>' +
                '</li>' +
                '</ul>' +
                '<h3>What Create and Edit Mean Day to Day</h3>' +
                '<p><strong>Create</strong> and <strong>Edit</strong> are the two levels you will meet most. Each applies to one park, kingdom, event, or unit (and a kingdom grant also covers its parks). Plainly: <strong>Edit</strong> is the working level for running things; <strong>Create</strong> adds the power to move players and hand out access to others.</p>' +
                '<table>' +
                '<thead><tr><th>Action</th><th>Edit</th><th>Create</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>Open <strong>Roles &amp; Permissions</strong> and grant or remove access</td><td>No</td><td>Yes</td></tr>' +
                '<tr><td>Seat or vacate a park or kingdom officer (the pencil button on the <strong>Officers</strong> card; the ORK itself accepts Edit, but the pencil only shows on the page for Create holders)</td><td>Pencil not shown</td><td>Yes</td></tr>' +
                '<tr><td>Merge two players (the <strong>Merge Players</strong> link on the Admin Tasks tab only shows for Create; the ORK itself accepts Edit for the same park or, across parks, at the kingdom)</td><td>Link not shown</td><td>Yes</td></tr>' +
                '<tr><td>Plan a court or print scrolls</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td>Enter Attendance button on the park page</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td><strong>Enter Awards</strong> button on the park page</td><td>No</td><td>Yes</td></tr>' +
                '<tr><td>Move a player (access to either park involved)</td><td>No</td><td>Yes</td></tr>' +
                '<tr><td>Suspend or lift a suspension (kingdom access)</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td>Retire or restore a park (kingdom access)</td><td>Yes</td><td>Yes</td></tr>' +
                '<tr><td>Ban or unban a player, grant global Admin</td><td colspan="2">ORK Administrators only</td></tr>' +
                '</tbody></table>' +
                '<p>Other buttons (dues, attendance, awards, surveys) each check their own level; if a button is missing, you lack that access at that park or kingdom, so ask an officer there who holds Create.</p>' +
                '<h3>Which Offices Come With Access</h3>' +
                '<p>Offices differ in what they carry. This is how the ORK sets them up for every park and kingdom:</p>' +
                '<table>' +
                '<thead><tr><th>Office</th><th>ORK access that comes with it</th></tr></thead>' +
                '<tbody>' +
                '<tr><td>Monarch</td><td>Create at that park or kingdom</td></tr>' +
                '<tr><td>Regent</td><td>Create at that park or kingdom</td></tr>' +
                '<tr><td>Prime Minister</td><td>Create at that park or kingdom</td></tr>' +
                '<tr><td>Champion</td><td>None &mdash; a title only</td></tr>' +
                '<tr><td>GMR (Guildmaster of Reeves)</td><td>None &mdash; a title only</td></tr>' +
                '</tbody></table>' +
                '<p>The ORK does not give the Monarch, Regent, and Prime Minister different powers: all three get the same Create access. Any split of duties (for example, the PM enters attendance and the Monarch handles awards) is your park&rsquo;s own custom, not something the ORK enforces. If a Monarch wants someone to have less, do not seat them in one of these offices; give them an Edit grant by hand instead.</p>' +
                '<h3>How Do I Know Which Access I Have?</h3>' +
                '<p>Look at your park or kingdom page while signed in:</p>' +
                '<ul>' +
                '<li><strong>Enter Attendance</strong> button in the page header, but no <strong>Admin Tasks</strong> tab (or a tab with only Scrolls or Court Planner): you have <strong>Edit</strong>.</li>' +
                '<li><strong>Enter Awards</strong> button, plus an <strong>Admin Tasks</strong> tab with the Players group (Create Player, Move Player) and a Park or Kingdom group holding <strong>Roles &amp; Permissions</strong>: you have <strong>Create</strong>.</li>' +
                '<li>Neither: you have no access there. Remember that Champion and GMR seats carry none.</li>' +
                '</ul>' +
                '<p>For a precise answer, ask an officer with Create to open Roles &amp; Permissions for your park or kingdom: your name is listed with your role (Create or Edit). A Monarch, Regent, or Prime Minister seat always gives Create.</p>' +
                '<h3>Offices Versus Permissions: Two Different Screens</h3>' +
                '<p><strong>Seating an officer</strong> sets who holds the title: use the pencil button (its tooltip reads &ldquo;Edit officers&rdquo;) on the <strong>Officers</strong> card of the park or kingdom page. The Officers card is also how you find out who your park or kingdom officers are, so you know whom to ask. <strong>Roles &amp; Permissions</strong> lists who holds access. On a park or kingdom page, open the <strong>Admin Tasks</strong> tab and click <strong>Roles &amp; Permissions</strong> in the <strong>Park</strong> group (park page) or <strong>Kingdom</strong> group (kingdom page). Events have a <strong>Roles &amp; Permissions</strong> button on the event page. Officers whose access came with their office appear there marked &ldquo;via officer&rdquo; with no Remove button. Extra people you add by hand appear there too and can be removed. You do not need to look at anything else behind the scenes: what you see on these two screens is the whole picture.</p>' +
                '<h3>Taking Over an Office</h3>' +
                '<p><strong>Does becoming an elected officer give ORK access automatically?</strong> Yes for Monarch, Regent, and Prime Minister &mdash; but only once someone with the right access <em>seats you</em> in the ORK. Being elected in person does nothing on its own. No administrator is needed; the ORK Administrators come in only if nobody at your park or kingdom can seat you.</p>' +
                '<ol>' +
                '<li>An officer at your park (or kingdom, for a kingdom office) uses the pencil on the <strong>Officers</strong> card to set you as the officer for the office. For a park, a kingdom officer can do this too. The ORK accepts Edit access or higher for this, but the pencil is only shown to people with Create, so in practice ask the Monarch, Regent, or Prime Minister. Not sure who they are? Open your park or kingdom page: the <strong>Officers</strong> card lists them.</li>' +
                '<li>The access linked to that office moves from the previous holder to you in the same step, so there is nothing to grant separately and the predecessor loses it.</li>' +
                '<li>Check it worked: open your park or kingdom page and look for the <strong>Admin Tasks</strong> tab, then <strong>Roles &amp; Permissions</strong> in it. Your name should show there marked &ldquo;via officer&rdquo;. If the tab is missing, you may need to sign out and back in.</li>' +
                '</ol>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Seating a Monarch, Regent, or Prime Minister hands that person Create access. Anyone who can seat officers can therefore make someone a Create-level officer, even though they cannot use Roles &amp; Permissions to grant access directly. This is how the ORK is built, so agree each seating with the Monarch (or the kingdom officers) first, and check the Audit Log if a seat looks wrong.</blockquote>' +
                '<p>If it has not happened, ask the park Monarch, the kingdom officers, or (last) an ORK Administrator (see <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a> for how to reach one). The old officer does not have to do anything. Champion and GMR are seated the same way but carry no access.</p>' +
                '<h3>Unit Managers</h3>' +
                '<p>A unit has its own access list, shown as the <strong>Managers</strong> card on the unit page. A unit manager can add a co-manager <em>themselves</em>: click the edit button on the Managers card, choose <strong>Add Manager</strong>, and pick the person. You do not need an officer for this. Officers (a park or kingdom officer with Edit access where the unit&rsquo;s members live) are only needed when the unit has no manager at all. Being named captain does not by itself make a person a manager, so give your co-leader the manager role from the Managers card, not just a title. Details are in <a href="#help/managing-units" class="orkdoc-xref" data-doc="managing-units">Managing Units</a>.</p>' +
                '<h3>How Authorization Is Assigned</h3>' +
                '<p>Office-based access comes with the office. When you set a park or kingdom officer (Monarch, Prime Minister, and so on), the access linked to that office moves to the new officer; when you vacate the office, it goes with it. Do not add or delete these grants by hand &mdash; set or vacate the officer instead (see <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a> and <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>).</p>' +
                '<p>For people who need access without holding an office &mdash; a deputy who enters attendance, an event steward, a unit manager &mdash; an officer adds a grant by hand from <strong>Roles &amp; Permissions</strong>.</p>' +
                '<h3>Granting Access by Hand</h3>' +
                '<p>You need Create access at the park, kingdom, or event. Use this for a deputy, scribe, or event steward who holds no office.</p>' +
                '<ol>' +
                '<li>Open your park or kingdom page, go to the <strong>Admin Tasks</strong> tab, and click <strong>Roles &amp; Permissions</strong> (for an event, use the <strong>Roles &amp; Permissions</strong> button on the event page).</li>' +
                '<li>In the card titled <strong>Add Park-Level Permission</strong> (or Kingdom or Event), type the persona or username in <strong>Player</strong> and pick the right person from the list. Check the park shown, since personas repeat.</li>' +
                '<li>Choose <strong>Role</strong>: <strong>Edit</strong> for attendance and everyday work, or <strong>Create</strong> only if they must also manage players and grant access.</li>' +
                '<li>Click <strong>Add</strong>. The person appears in the table below.</li>' +
                '</ol>' +
                '<p>To remove a hand-made grant, click <strong>Remove</strong> beside the name, then click <strong>Confirm?</strong> within a few seconds. Grants marked &ldquo;via officer&rdquo; have no Remove button; vacate the office instead.</p>' +
                '<h3>Who Can Grant Access</h3>' +
                '<ul>' +
                '<li>You can open <strong>Roles &amp; Permissions</strong> for a park, kingdom, or event only if you hold <strong>Create</strong> access there. Edit access does not let you grant.</li>' +
                '<li>Only an ORK Administrator can grant the system-wide <strong>Admin</strong> role.</li>' +
                '<li>Legends (In Memoriam) cannot be given new permissions.</li>' +
                '<li>Grant the narrowest scope and lowest level that does the job: park before kingdom, <strong>Edit</strong> before <strong>Create</strong>. Do not grant access as a favor, and check with the officers of that park or kingdom first.</li>' +
                '</ul>' +
                '<h3>Authorization Hierarchy</h3>' +
                '<p>Authorization cascades through the organizational structure:</p>' +
                '<ul>' +
                '<li><strong>Kingdom authorization</strong> cascades down to all parks within that kingdom.</li>' +
                '<li><strong>Park authorization</strong> cascades to events hosted by that park.</li>' +
                '<li><strong>Unit authorization</strong> can also be granted by kingdom-level officers.</li>' +
                '</ul>' +
                '<h3>Viewing &amp; Managing Authorizations</h3>' +
                '<p>ORK Administrators can view, add, and remove authorizations system-wide from <strong>Global Permissions</strong> on the Admin Dashboard. Each entry shows the player, the role, when they were last seen, and when the grant was last modified. To add one, search for the player by persona and choose the entity and role.</p>' +
                '<p>Kingdom and park officers manage their own grants from <strong>Roles &amp; Permissions</strong> on the <strong>Admin Tasks</strong> tab of their kingdom or park page.</p>' +
                '<h3>Who Can See the Lists</h3>' +
                '<ul>' +
                '<li>The <strong>system-wide</strong> list of authorizations (Global Permissions) is visible only to signed-in ORK Administrators.</li>' +
                '<li>Lists for one specific park, kingdom, event, or unit are unaffected &mdash; for example, a unit\'s page still shows who manages that unit.</li>' +
                '</ul>' +
                '<h3>Granting Global Admin</h3>' +
                '<p>The Global Permissions page includes a <strong>Granting guide</strong> button that opens the &ldquo;Granting and reviewing access&rdquo; part of the Administrator Guide (see <a href="#help/admin-guide" class="orkdoc-xref" data-doc="admin-guide">ORK Administrator Guide</a>). Read it before granting system-wide access. The administrators table shows each admin\'s <strong>Last Seen</strong> date &mdash; their last activity on the ORK (any signed-in page or app request), to the day.</p>' +
                '<ul>' +
                '<li>Do not add global admins without a good use case, and run the request by the other admins first.</li>' +
                '<li>If the person&rsquo;s work is all inside one kingdom, grant <strong>Create</strong> through that kingdom&rsquo;s Roles &amp; Permissions instead of global admin.</li>' +
                '<li>Review the list regularly and remove global admin from anyone who no longer needs it. It can be granted again later in a minute.</li>' +
                '</ul>' +
                '<h3>Scoped Admin Grants Stay Scoped</h3>' +
                '<p>An <strong>Admin</strong> role granted for a specific park or kingdom applies only to that park or kingdom. Scoped Park Admin and Kingdom Admin grants are no longer treated as system-wide authority &mdash; only a true ORK Admin authorization (with no specific entity) carries global override across the entire ORK.</p>' +
                '<p>To make this clear, a player\'s profile banner surfaces any scoped Park Admin or Kingdom Admin grants they hold, so you can see at a glance the exact scope of someone\'s elevated access.</p>' +
                '<h3>Restrict Mundane Name Visibility</h3>' +
                '<p>The setting formerly called &ldquo;Restricted Account&rdquo; is now named <strong>Restrict Mundane Name Visibility</strong>, which better describes what it does: while it is on, only kingdom officers and ORK admins can see that player\'s mundane (legal) name and email. Players can now toggle their own Restrict Mundane Name Visibility setting from their profile, rather than relying on an officer to set it for them.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> If an officer steps down or is replaced, vacate their office so the linked access leaves with it, and remove any extra grants you added by hand in <strong>Roles &amp; Permissions</strong>. Those stay in place until someone deletes them.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Every permission change is recorded in the Audit Log, but the log does not say which permission allowed an action. If a grant looks wrong or a login may have been misused, tell an ORK Administrator right away (see <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a> for how to reach one).</blockquote>'
            },
            {
              id: 'audit-log',
              officer: true,
              title: 'Audit Log',
              audience: 'admin',
              related: ['admin-dashboard', 'permissions', 'admin-guide'],
              body:'<h2>Audit Log</h2>' +
                '<p>The Audit Log is a searchable record of sensitive changes made throughout the ORK. Whenever an officer or administrator performs an action that alters important data &mdash; creating or editing a player, changing park or kingdom settings, recording attendance, granting or revoking permissions, editing awards, and more &mdash; the system records who did it, when, and exactly what changed. The log gives administrators a reliable way to answer the question &ldquo;who changed this, and what did it look like before?&rdquo;</p>' +
                '<h3>What Gets Logged</h3>' +
                '<p>The log captures the kinds of actions that are worth keeping an accountable history of, including:</p>' +
                '<ul>' +
                '<li>Player creation and edits, merges, moves, suspensions, and bans</li>' +
                '<li>Park and kingdom record changes</li>' +
                '<li>Attendance entries and revocations</li>' +
                '<li>Award edits and award recommendation actions</li>' +
                '<li>Permission (authorization) grants and revocations</li>' +
                '<li>Waiver changes</li>' +
                '<li>Event edits: details, dates, fees, schedule, staff, publishing, and cancelling or postponing</li>' +
                '</ul>' +
                '<h3>Filtering the Log</h3>' +
                '<p>The viewer opens to the last seven days by default. You can narrow the results using these filters:</p>' +
                '<ul>' +
                '<li><strong>Start Date</strong> and <strong>End Date</strong> &mdash; The date range to search.</li>' +
                '<li><strong>Action Type</strong> &mdash; Limit the log to a single type of change (for example, only attendance edits or only permission grants). Leave it on <strong>All</strong> to see everything.</li>' +
                '<li><strong>By Whom</strong> &mdash; Show only changes made by one person. Type a name to search, or paste a player ID.</li>' +
                '<li><strong>Affected Record</strong> &mdash; Focus on changes to one specific player, park, kingdom, event, or unit. Pick the record type first, then search by name or paste an ID.</li>' +
                '</ul>' +
                '<p>Click <strong>Run</strong> to apply the filters, or <strong>Clear Filters</strong> to go back to the default view. Results come 50 to a page, newest first, with page links at the bottom. Narrow the dates if the page you want is far down.</p>' +
                '<h3>Common Investigations</h3>' +
                '<ul>' +
                '<li><strong>Who changed this player?</strong> Set <strong>Affected Record</strong> to Player, search the persona, and widen the date range.</li>' +
                '<li><strong>What did this officer do?</strong> Put their name in <strong>By Whom</strong>. Useful after a report of a compromised or misused account.</li>' +
                '<li><strong>Who has a permission now?</strong> Choose the permission-grant Action Type for the dates you care about, then compare with Global Permissions.</li>' +
                '<li><strong>Was a merge or move done correctly?</strong> Filter the player and open the entry; the details hold the record as it was before.</li>' +
                '</ul>' +
                '<h3>Reading an Entry</h3>' +
                '<p>Each row summarizes one action with a labeled <strong>action badge</strong> (such as &ldquo;Park Details Updated&rdquo;), the person who performed it, the affected record, and a timestamp. Expanding a row reveals a structured detail panel:</p>' +
                '<ul>' +
                '<li><strong>Before &amp; After</strong> &mdash; For edits, a side-by-side table highlights exactly which fields changed, showing the previous value next to the new one.</li>' +
                '<li><strong>Name resolution with links</strong> &mdash; Record IDs stored in the raw data are translated into readable names (players, parks, kingdoms, events, units, awards) and linked to their profiles, so you can jump straight to the affected record.</li>' +
                '<li><strong>Record IDs</strong> &mdash; The underlying identifiers remain visible for precise reference.</li>' +
                '</ul>' +
                '<h3>Coverage</h3>' +
                '<p>History is uneven before mid-2026: player, award, and attendance changes go back to 2016, but permission changes have only been logged since May 2026. The log records who made a change, not which permission allowed it, so it cannot tell whether someone acted as an administrator or as an officer.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The Audit Log is available to ORK Administrators only. It is a read-only history &mdash; viewing the log never changes any data. Open it from <strong>Audit Log</strong> in the Reports list on the Admin Dashboard.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Entries can show before-and-after values from player records, which may include names and other personal details. Look only at what the investigation needs, and do not paste or screenshot entries into public channels. When you correct something, post a short note (what, where, who asked) in the admin log channel without private details &mdash; see the <a href="#help/admin-guide" class="orkdoc-xref" data-doc="admin-guide">ORK Administrator Guide</a>.</blockquote>'
            },
            {
              id: 'player-merge',
              officer: true,
              title: 'Merging Duplicate Players',
              audience: 'officer',
              related: ['player-admin', 'audit-log', 'kingdom-admin', 'managing-park'],
              body: '<h2>Merging Duplicate Players</h2>' +
                '<p>When a single person ends up with two player records &mdash; for example, one created at a demo and another made later at their home park &mdash; the duplicate accounts can be combined into one. Merging consolidates all of a player\'s history into a single record.</p>' +
                '<h3>How Merging Works</h3>' +
                '<ol>' +
                '<li><strong>Merge Players</strong> &mdash; open the <strong>Admin Tasks</strong> tab on your park or kingdom page and click <strong>Merge Players</strong> in the <strong>Players</strong> group. (The Players list on the same pages has a gear menu with the same link.) ORK Administrators can also use the Merge Players card on the Admin Dashboard.</li>' +
                '<li><strong>Player to Keep</strong> &mdash; search for and select the record that will remain. Choose the older, more complete record: the one with the right persona, the login the player actually uses, and the profile you want to keep.</li>' +
                '<li><strong>Player to Remove</strong> &mdash; search for and select the duplicate. The window marks it as permanently deleted.</li>' +
                '<li>Read the &ldquo;What will happen&rdquo; list, check both names once more, then click <strong>Merge Players</strong>.</li>' +
                '</ol>' +
                '<h3>What Moves and What Is Lost</h3>' +
                '<p>These move from the removed player to the kept player: attendance, awards and award history, officer roles, authorizations, unit memberships, dues, notes, award recommendations, beltline requests still waiting for an answer, event RSVPs, and event payments. Attendance on a date the kept player already has is dropped rather than duplicated. If the two records were in a beltline with each other (one had taken the other), that association is ended and any request between them is removed.</p>' +
                '<p>These are <em>not</em> carried over, and are deleted with the removed account: its login details, its linked Amtgard sign-in, and its profile design (colors, About text, and similar). The kept player keeps their own login and profile exactly as they were. If the removed profile held something the player wants, copy it across before you merge.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Merging is permanent and cannot be reversed. There is no un-merge. Verify both accounts carefully before proceeding &mdash; confirm with the player or their park that they are genuinely the same person, and that you have <strong>Player to Keep</strong> and <strong>Player to Remove</strong> the right way around.</blockquote>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If two <em>different</em> people were merged by mistake, stop and contact an ORK Administrator immediately without making further changes. Do not try to repair it by editing records &mdash; the Audit Log keeps a snapshot of both players from before the merge to work from.</blockquote>' +
                '<h3>Who Can Merge Players</h3>' +
                '<p>ORK Administrators can merge any two players. Officers with sufficient management rights can merge duplicates within their own scope:</p>' +
                '<ul>' +
                '<li><strong>ORK Administrators</strong> &mdash; Can merge any two players, system-wide.</li>' +
                '<li><strong>Kingdom officers</strong> &mdash; Can merge two players who are both in their kingdom, including players from different parks of that kingdom.</li>' +
                '<li><strong>Park officers</strong> &mdash; Can merge two players who are both in their park. Two players from different parks need a kingdom officer; two players from different kingdoms need an ORK Administrator.</li>' +
                '<li><strong>Legends</strong> (players marked In Memoriam) &mdash; A Legend can only be merged with another Legend, and only by someone who may manage both records. A Legend cannot be merged into an ordinary player or the other way round.</li>' +
                '</ul>' +
                '<p>The <strong>Merge Players</strong> link sits in the Players group of the <strong>Admin Tasks</strong> tab on a park or kingdom page, and is shown to people with Create access there. It only appears if you have the permission to use it. If you do not see it, or the merge is refused, you do not currently have merge rights at that level &mdash; ask an officer one level up, or an ORK Administrator.</p>' +
                '<h3>Which Record Should I Keep?</h3>' +
                '<p>Choose as <strong>Player to Keep</strong> the record the person actually signs in with, that has the most history, and that carries the persona they want. The other record, the <strong>Player to Remove</strong>, is deleted. These two names are the only ones used on the Merge Players window, so use them as your checklist. Worked example: Sam has an old record &ldquo;Sam the Bold&rdquo; (12 attendances, signs in with it) and a new duplicate &ldquo;Sam&rdquo; made at a demo day. Put &ldquo;Sam the Bold&rdquo; in <strong>Player to Keep</strong> and &ldquo;Sam&rdquo; in <strong>Player to Remove</strong>. If you swap them, the demo-day record survives and the real login is deleted. After the merge, the kept record&rsquo;s username, password, email, persona name, and profile stay exactly as they were. The removed record&rsquo;s persona name is not added to the kept record, so if the person wants it remembered, note it somewhere before you merge. Ask the player which username they use, and tell them it will be the one that survives.</p>' +
                '<h3>Different Parks and Kingdoms</h3>' +
                '<ul>' +
                '<li><strong>Same park:</strong> an officer with Edit access or higher at that park can merge. The ORK accepts Edit, but the Merge Players link is only shown to officers with Create access (matching the table in Permissions &amp; Authorization), so a deputy with Edit only will not see the link; ask a Create holder or an ORK Administrator.</li>' +
                '<li><strong>Different parks, same kingdom:</strong> you need Edit access or higher at the kingdom, so a kingdom officer does it. You do not need to Move Player first.</li>' +
                '<li><strong>Different kingdoms:</strong> only an ORK Administrator can do this, whichever kingdom you belong to. Your own kingdom officers cannot, even if one of the records is theirs. Ask in the ORK Discord help channel (see <a href="#help/player-admin" class="orkdoc-xref" data-doc="player-admin">Player Administration</a>), giving both personas and parks and saying which record should be kept. Do not post legal names or emails publicly.</li>' +
                '<li>If you do not have rights, the <strong>Merge Players</strong> menu item may be missing at your park, or the merge is refused with a permission message.</li>' +
                '</ul>' +
                '<h3>Preview, Practice and Mistakes</h3>' +
                '<p>There is no practice mode. The Merge Players window opens with a red permanent-and-cannot-be-undone warning, then two search boxes: <strong>Player to Keep</strong> and <strong>Player to Remove</strong> (the latter is labelled as permanently deleted). Once you pick both, a <strong>What will happen when you click Merge</strong> list appears. It says attendance (duplicate dates dropped), awards and award history, officer roles, unit memberships and notes are transferred to the kept player, and that the removed player\'s account record is permanently deleted, naming both players. The <strong>Merge Players</strong> button stays disabled until both are chosen. That list is the only preview. Only the officer doing the merge sees it; the player does not, so ask them to confirm which name they use before you start. The merge cannot be undone from the screen. If it was done backwards or on the wrong people, stop making changes and contact an ORK Administrator right away; the Audit Log keeps a snapshot of both players from before the merge, which the administrator works from. An administrator cannot promise a full repair, so check twice first.</p>' +
                '<h3>Before You Merge</h3>' +
                '<ul>' +
                '<li>Confirm identity with the player or an officer who knows them. Similar personas are not proof of a duplicate.</li>' +
                '<li>Open both profiles and compare attendance, awards, and parks. Decide which is the Keep record and write both names down.</li>' +
                '<li>Read the two names in the window out loud against your notes: the one in <strong>Player to Remove</strong> is the one that disappears.</li>' +
                '<li>If the two accounts are in different kingdoms, ask the officers of both kingdoms to agree and make sure an ORK Administrator is involved.</li>' +
                '<li>Afterwards, open the kept player and check the result. The merge is recorded in the <a href="#help/audit-log" class="orkdoc-xref" data-doc="audit-log">Audit Log</a>.</li>' +
                '</ul>'
            },
            {
              id: 'server-health',
              officer: true,
              title: 'Server Health',
              audience: 'admin',
              related: ['admin-dashboard', 'weather', 'audit-log'],
              body:'<h2>Server Health</h2>' +
                '<p>The Server Health page is a technical diagnostics dashboard for the people who keep the ORK running. It surfaces live information about the application and database so a technical administrator can spot trouble before it affects users.</p>' +
                '<h3>What It Reports</h3>' +
                '<ul>' +
                '<li><strong>PHP-FPM workers</strong> &mdash; How many web-request workers are busy or idle.</li>' +
                '<li><strong>Database metrics</strong> &mdash; Statements per second, active queries, and other database activity indicators.</li>' +
                '<li><strong>Cache checks</strong> &mdash; The status of the Memcache and OPcache layers that keep the site fast.</li>' +
                '<li><strong>Weather API stats</strong> &mdash; Usage of the external weather service.</li>' +
                '<li><strong>Weather Data Freshness</strong> &mdash; How current each park\'s stored forecast is, including parks with a stale row (older than 4 hours) and parks with no weather data at all.</li>' +
                '<li><strong>Active Queries</strong> and <strong>Active Workers</strong> &mdash; The database queries and web requests running right now.</li>' +
                '<li><strong>Optional Checks</strong> &mdash; On-demand buttons: Check Filesystem, Check Memcache, Check OPcache, Refresh Weather, and Weather API Stats.</li>' +
                '<li><strong>Threshold Events</strong> &mdash; A history of moments when a monitored metric crossed a warning level: all web workers busy, requests waiting in the listen queue, many database queries running at once, or row-lock waits. It has a <strong>Clear</strong> button.</li>' +
                '</ul>' +
                '<h3>How It Behaves</h3>' +
                '<ul>' +
                '<li>Open it from <strong>Server Health</strong> in the Reports list on the Admin Dashboard.</li>' +
                '<li>The live figures refresh by themselves every two seconds while the page is open.</li>' +
                '<li>The Threshold Events list is kept only in your browser tab. It starts empty each time you open or reload the page and is not saved anywhere, so it shows only what happened while you were watching.</li>' +
                '<li>The <strong>Optional Checks</strong> buttons (Check Filesystem, Check Memcache, Check OPcache, Refresh Weather, Weather API Stats) run only when you click them. <strong>Refresh Weather</strong> refreshes forecasts for parks, so use it deliberately rather than repeatedly.</li>' +
                '</ul>' +
                '<p>A <strong>Load Test</strong> panel appears only on development servers, never on the live ORK.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> This page is for technical administrators only and is restricted to ORK Administrators. The figures here describe server infrastructure, not Amtgard records, and are not needed for day-to-day officer tasks.</blockquote>'
            },
            {
              id: 'admin-guide',
              officer: true,
              title: 'ORK Administrator Guide',
              audience: 'admin',
              since: '3.5.8',
              related: ['admin-dashboard', 'permissions', 'audit-log', 'player-merge'],
              body:'<h2>ORK Administrator Guide</h2>' +
                '<p>The <strong>ORK Administrator Guide</strong> is a page inside the ORK written for global administrators. It explains what global admin is, when to use it, and &mdash; just as important &mdash; when not to.</p>' +
                '<h3>Where to Find It</h3>' +
                '<p>Open it from the Admin Dashboard: the <strong>Admin Guide</strong> badge in the header, the <strong>Read the guide</strong> button, or <strong>Administrator Guide</strong> under Quick Links. The Global Permissions page also links to it with a <strong>Granting guide</strong> button. The guide is available to ORK Administrators only, and shows when it was last updated.</p>' +
                '<h3>What It Covers</h3>' +
                '<ul>' +
                '<li><strong>What global admin is</strong> and <strong>the core principle</strong> behind using it.</li>' +
                '<li><strong>Do</strong> and <strong>Don\'t</strong> lists, and how to help the community.</li>' +
                '<li><strong>High-impact actions</strong> such as merges and transfers that are hard to undo (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>).</li>' +
                '<li><strong>Granting and reviewing access</strong> &mdash; grant the narrowest scope and lowest level that does the job, and review the administrators list regularly using its Last Seen dates.</li>' +
                '<li><strong>Accounts and security</strong>, <strong>what is logged</strong> in the <a href="#help/audit-log" class="orkdoc-xref" data-doc="audit-log">Audit Log</a>, and what to do <strong>when unsure</strong>.</li>' +
                '</ul>' +
                '<h3>The Short Version</h3>' +
                '<p>Before you act on anything as an administrator, ask three questions:</p>' +
                '<ol>' +
                '<li><strong>Is this mine to do?</strong> If a park or kingdom officer can do it, point the request to them and show them how.</li>' +
                '<li><strong>Was I asked?</strong> Changes in another kingdom should come from that kingdom&rsquo;s officers or the player concerned.</li>' +
                '<li><strong>Can it be undone?</strong> If not (merges, park transfers, bulk removals), slow down and get a second admin or the affected officers to agree.</li>' +
                '</ol>' +
                '<ul>' +
                '<li>Confirm identity before touching an account: email changes, password resets, and merges should be confirmed with the player or their officers.</li>' +
                '<li>Use your own named account, never a shared admin login, so every change can be traced to a person.</li>' +
                '<li>After an admin action worth tracking, post a one-line note (what, where, who asked) in the admin log channel on the ORK Discord, leaving out legal names and emails.</li>' +
                '<li>Sign out on devices you do not own; a session otherwise stays valid for about 30 days.</li>' +
                '<li>If something looks tampered with, stop, note what you saw and when, and report it to the other admins.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> If a person\'s work is all inside one kingdom, the guide recommends granting a permission through that kingdom\'s Roles &amp; Permissions rather than global admin (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>).</blockquote>'
            },
            {
              id: 'release-utilization',
              officer: true,
              title: 'Release Feature Utilization',
              audience: 'admin',
              since: '3.5.3',
              related: ['admin-dashboard', 'surveys-results', 'bonus-credits-managing'],
              body:'<h2>Release Feature Utilization</h2>' +
                '<p>The <strong>Release Feature Utilization</strong> report shows how much each ORK release\'s new features are actually being used. It helps the ORK team see which features have caught on and which need more attention.</p>' +
                '<h3>Where to Find It</h3>' +
                '<p>Open it from the <strong>Reports</strong> list on the Admin Dashboard. It is available to ORK Administrators only.</p>' +
                '<h3>How It Is Organized</h3>' +
                '<p>The <strong>Releases</strong> menu on the left lists each release by version and name. Each release has a card per feature, with headline numbers and charts &mdash; for example, Event Payments, Dues Payment Setup, Beltline Requests, Court Planner, Recommendations Manager, Surveys Created, Survey Responses &amp; Trends, Bonus Credits Awarded, Event Schedule &amp; Activity Leads, and Account Helper.</p>' +
                '<p>The numbers are counted live, a card at a time. Each card starts as a grey outline and fills in shortly before you scroll to it, so choosing a release from the menu goes straight there without waiting for everything above it. The <strong>Print</strong> button loads every remaining card first, then opens the print window. The date and time at the top, on screen and on paper, are when you opened the report.</p>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A card that says its numbers could not be read is a fault in the report, not a sign that nobody uses the feature. Choose <strong>Try again</strong> on the card, and tell the ORK team if it keeps happening.</blockquote>' +
                '<h3>A Few Cards in Detail</h3>' +
                '<ul>' +
                '<li><strong>Multi-Device Sessions</strong> &mdash; Players can now stay signed in on up to six devices at once; signing in on a seventh signs the oldest one out. The card shows signed-in players right now, active sessions, players with two or more sessions, and sign-ins over the last 7 and 30 days.</li>' +
                '<li><strong>Paying Dues</strong> &mdash; How many times the Pay dues panel was opened, how many times its payment button was pressed, and how many of those players had dues recorded afterwards. The ORK does not see the payment itself.</li>' +
                '<li><strong>Regalia Preferences</strong> &mdash; Counts of players only. The report never reads anyone\'s measurements.</li>' +
                '<li><strong>RSVP show rate</strong> (Event RSVP) &mdash; Players who said they were going and signed in at that event date. Cancelled and postponed events are left out.</li>' +
                '<li><strong>Survey Responses &amp; Trends</strong> &mdash; Shows survey completion, including <strong>Typical time to complete</strong> (the median, in minutes) and <strong>95% finish within</strong> (the 95th percentile). The median is used because a few very long sessions made an average misleading.</li>' +
                '</ul>' +
                '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Compare a feature against the size of the audience it is meant for. A kingdom-officer tool used by a few dozen people is doing well with small numbers, while a player-facing feature needs far more. Cards for a brand-new release will look quiet for the first weeks, so judge adoption over time rather than on release day.</blockquote>' +
                '<h3>Platform Trends</h3>' +
                '<p>For a public view of overall ORK usage over time &mdash; visitors, sign-ins by kind of app, players on the field each week, and site traffic &mdash; see <strong>Platform Trends</strong>, linked from the Amtgard Week in Review (&ldquo;Also worth a visit: Platform Trends&rdquo;, and <strong>Trends</strong> in its footer). Each chart there has a <strong>Data table</strong> you can expand.</p>'
            }
          ]
        }

    ]
};

/* ========== ORK Documentation Task Index ========== */
window.ORKDOC_TASKS = [
    // Player tasks
    {label: 'Reset my password', article: 'forgot-password', audience: 'player'},
    {label: 'Log out of every device', article: 'logging-in', audience: 'player'},
    {label: 'Find a player or park', article: 'search', audience: 'player'},
    {label: 'Turn on dark mode', article: 'dark-mode', audience: 'player'},
    {label: 'Customize my profile', article: 'design-my-profile', audience: 'player'},
    {label: 'Upload my photo or heraldry', article: 'heraldry', audience: 'player'},
    {label: 'Check my class levels', article: 'amtgard-classes', audience: 'player'},
    {label: 'Recommend someone for an award', article: 'award-recommendations', audience: 'player'},
    {label: 'Add my knight, squire, page or apprentice to my beltline', article: 'my-beltline', audience: 'player'},
    {label: 'Confirm or decline a beltline request', article: 'my-beltline', audience: 'player'},
    {label: 'Print my scrolls', article: 'print-my-scrolls', audience: 'player'},
    {label: 'RSVP to an event', article: 'rsvp-attendance', audience: 'player'},
    {label: 'Take a survey', article: 'surveys-answering', audience: 'player'},
    {label: 'Take the Reeve\'s or Corpora test', article: 'qualtests-taking', audience: 'player'},
    {label: 'Check the park day weather', article: 'weather', audience: 'player'},
    {label: 'Start a company or household', article: 'managing-units', audience: 'player'},
    {label: 'Log in to the ORK', article: 'logging-in', audience: 'player'},
    {label: 'Log in with no email on file or a forgotten username', article: 'forgot-password', audience: 'player'},
    {label: 'Look up what a word means (PM, GMR, persona)', article: 'glossary', audience: 'player'},
    {label: 'Switch to dyslexia-friendly fonts', article: 'accessibility-fonts', audience: 'player'},
    {label: 'Export a table to CSV', article: 'working-with-tables', audience: 'player'},
    {label: 'Use the ORK on my phone', article: 'navigation', audience: 'player'},
    {label: 'Fix a wrong or missing award on my profile', article: 'viewing-awards', audience: 'player'},
    {label: 'Change my persona name or pronouns', article: 'editing-profile', audience: 'player'},
    {label: 'Hide my real name and email', article: 'profile-name-and-colors', audience: 'player'},
    {label: 'Understand ladder ranks, Masterhoods and knighthoods', article: 'understanding-awards', audience: 'player'},
    {label: 'Trace a knight\'s or paragon\'s beltline', article: 'beltline-explorers', audience: 'player'},
    {label: 'Find out when my park meets', article: 'park-schedule', audience: 'player'},
    {label: 'Check my attendance history', article: 'how-attendance-works', audience: 'player'},
    {label: 'Find my bonus credits', article: 'bonus-credits', audience: 'player'},
    {label: 'Check whether my dues have expired', article: 'waivers-dues', audience: 'player'},
    {label: 'Pay my dues', article: 'waivers-dues', audience: 'player'},
    {label: 'See who is playing right now', article: 'live-attendance', audience: 'player'},
    {label: 'Understand why a unit is on my profile', article: 'understanding-units', audience: 'player'},
    // Officer tasks
    {label: 'Enter attendance', article: 'park-attendance', audience: 'officer'},
    {label: 'Make a sign-in QR code', article: 'event-signin-links', audience: 'officer'},
    {label: 'Give an award', article: 'giving-awards', audience: 'officer'},
    {label: 'Enter several ranks or awards in a row', article: 'giving-awards', audience: 'officer'},
    {label: 'Run a court', article: 'court-planner', audience: 'officer'},
    {label: 'Move an award to a different court', article: 'court-planner', audience: 'officer'},
    {label: 'Choose who gives an award at court', article: 'court-planner', audience: 'officer'},
    {label: 'Put a court in order', article: 'court-planner', audience: 'officer'},
    {label: 'Work the recommendations queue', article: 'recommendations-manager', audience: 'officer'},
    {label: 'See which recommendations were seconded recently', article: 'award-specialty-reports', audience: 'officer'},
    {label: 'Print scrolls for a court or event', article: 'officer-scroll-printing', audience: 'officer'},
    {label: 'Create an event', article: 'creating-events', audience: 'officer'},
    {label: 'Show another kingdom\'s event on my kingdom page', article: 'kingdom-events', audience: 'officer'},
    {label: 'Build an event schedule', article: 'event-schedule-board', audience: 'officer'},
    {label: 'Run a tournament', article: 'creating-tournament', audience: 'officer'},
    {label: 'Build a survey', article: 'surveys-building', audience: 'officer'},
    {label: 'Set up qualification tests', article: 'qualtests-setup', audience: 'officer'},
    {label: 'Check voting eligibility', article: 'voting-eligibility', audience: 'officer'},
    {label: 'Move a player', article: 'kingdom-admin', audience: 'officer'},
    {label: 'Merge duplicate players', article: 'player-merge', audience: 'officer'},
    {label: 'Enter attendance from my phone', article: 'park-attendance', audience: 'officer'},
    {label: 'Fix the wrong date or class on an attendance entry', article: 'park-attendance', audience: 'officer'},
    {label: 'Let players sign themselves in with a QR code', article: 'park-attendance', audience: 'officer'},
    {label: 'Register a brand-new player at the park', article: 'park-new-players', audience: 'officer'},
    {label: 'Add or change a park day', article: 'managing-park', audience: 'officer'},
    {label: 'Change my park\'s officers', article: 'managing-park', audience: 'officer'},
    {label: 'Export attendance to CSV', article: 'attendance-reports', audience: 'officer'},
    {label: 'Hand off officer positions at reign change', article: 'kingdom-admin', audience: 'officer'},
    {label: 'Find players overdue for an award', article: 'smart-court', audience: 'officer'},
    {label: 'Give a player a custom title', article: 'custom-titles', audience: 'officer'},
    {label: 'Record a dues payment for a player', article: 'waivers-dues', audience: 'officer'},
    {label: 'Let my park\'s members pay dues online', article: 'dues-payment-setup', audience: 'officer'},
    {label: 'Add a Test Manager', article: 'qualtests-setup', audience: 'officer'},
    {label: 'Import test questions in bulk', article: 'qualtests-questions', audience: 'officer'},
    {label: 'See who has passed the Reeve\'s Test', article: 'qualtests-results', audience: 'officer'},
    {label: 'Let players sign in at the gate with a QR code', article: 'event-signin-links', audience: 'officer'},
    {label: 'Check people in at an event gate', article: 'gate-mode', audience: 'officer'},
    {label: 'Register a newcomer at an event', article: 'gate-mode', audience: 'officer'},
    {label: 'Record who has paid for an event', article: 'event-payments', audience: 'officer'},
    {label: 'Cancel or postpone an event', article: 'creating-events', audience: 'officer'},
    {label: 'Running your first event, start to finish', article: 'running-first-event', audience: 'officer'},
    {label: 'Add a member to my unit or hand it to someone else', article: 'managing-units', audience: 'officer'},
    {label: 'Export a report to a spreadsheet', article: 'reports-overview', audience: 'officer'},
    {label: 'See who has paid dues or is active', article: 'attendance-roster-reports', audience: 'officer'},
    {label: 'See how new players found us and who stayed', article: 'player-recruitment', audience: 'officer'},
    {label: 'Build a custom list with Population Explorer', article: 'population-explorer', audience: 'officer'},
    {label: 'Count awards given in a time period', article: 'award-explorer', audience: 'officer'},
    {label: 'Find who is Reeve or Corpora qualified', article: 'award-specialty-reports', audience: 'officer'},
    {label: 'See survey results', article: 'surveys-results', audience: 'officer'},
    {label: 'Give a bonus credit', article: 'bonus-credits-managing', audience: 'officer'},
    {label: 'Suspend a player or lift a suspension', article: 'player-admin', audience: 'officer'},
    {label: 'Give someone access to my park or kingdom', article: 'permissions', audience: 'officer'},
    {label: 'Prime Minister quick guide', article: 'prime-minister-guide', audience: 'officer'},
    {label: 'Get started as a new Monarch', article: 'new-monarch-start-here', audience: 'officer'},
    {label: 'Retire a park that has closed', article: 'inactivity-reports', audience: 'officer'},
    // Admin tasks
    {label: 'Grant officer permissions', article: 'permissions', audience: 'admin'},
    {label: 'Review the audit log', article: 'audit-log', audience: 'admin'},
    {label: 'Check server health', article: 'server-health', audience: 'admin'},
    {label: 'Transfer a park to another kingdom', article: 'admin-dashboard', audience: 'admin'},
    {label: 'Read the Administrator Guide', article: 'admin-guide', audience: 'admin'},
    {label: 'See which new features are being used', article: 'release-utilization', audience: 'admin'},
    {label: 'Recommend an award for someone who has passed away', article: 'award-recommendations', audience: 'player'},
    {label: 'Add my own milestone to my timeline', article: 'about-and-milestones', audience: 'player'},
    {label: 'Correct the date a player started', article: 'editing-profile', audience: 'officer'},
    {label: 'Leave a unit', article: 'understanding-units', audience: 'player'},
    {label: 'Record online attendance', article: 'how-attendance-works', audience: 'officer'},
    {label: 'Reset waivers for my park', article: 'managing-park', audience: 'officer'},
    {label: 'Add a kingdom-specific award or award alias', article: 'kingdom-admin', audience: 'officer'},
    {label: 'Hide a recommendation from players or pass it down to a park', article: 'recommendations-manager', audience: 'officer'},
    {label: 'Plan the feast and see dietary needs', article: 'event-planning', audience: 'officer'},
    {label: 'Open, close or share a survey', article: 'surveys-running', audience: 'officer'},
    {label: 'Retire a unit or bring it back', article: 'managing-units', audience: 'officer'},
    {label: 'Create a new player account', article: 'player-admin', audience: 'officer'},
    {label: 'Merge duplicate units', article: 'managing-units', audience: 'admin'}
];
