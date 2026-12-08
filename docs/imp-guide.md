# The Photo Library — How to Use

The photo library (IMP, the ORK's marketing tools) is a shared stock of Amtgard photos that
officers and their social media volunteers can use in posts, flyers and newsletters. The post
studio turns a library photo into a ready-to-post image in a minute: the right size for each
platform, a look, a banner with your title, your group's heraldry and the photographer's credit.

Every photo in the library was released by the person who uploaded it, under the
**Amtgard Media Release**. Read this page before you upload or post.

> **The release is a draft.** The Amtgard Media Release is waiting for legal review and is not
> in force yet. Its wording may change before the photo library is turned on for real use.

---

## The one rule that never bends

**Photos may never show anyone under 18.**

Not in the background, not in a crowd shot, not with their parent's permission. If you aren't
sure, don't upload it. If you see one in the library, report it (see *Takedowns* below): the
photo is hidden everywhere the moment you send the report.

---

## The Amtgard Media Release, in plain words

When you upload a photo you grant the release for it. The full text is on the
[Amtgard Media Release](index.php?Route=Imp/release) page, which anyone can read without
signing in, so you can send the link to a photographer before they agree. In short:

- **Who gets to use the photo.** Amtgard International and its groups: kingdoms,
  principalities, parks, Amtgard events and the people running them, Amtgard-wide bodies, and
  their official websites, social media and newsletters, along with the officers and volunteers
  acting for them.
- **What they may do with it.** Use it to promote, publicize, document and recruit for Amtgard,
  for as long as they like, without paying for it. They may crop it, recolor it, apply filters,
  and add titles, frames, logos and heraldry. They may not sell the photo by itself, and they may
  not edit it in a way that makes fun of or misrepresents the people in it.
- **What you promise.** You took the photo or have the photographer's permission; everyone you
  can identify in it agreed to its use; **no one in it is under 18**; and as far as you know it
  doesn't infringe anyone else's rights.
- **Who keeps the copyright.** The photographer does. The release isn't exclusive, so the
  photographer can still use, sell or license the photo to anyone else.

### Credit: required or not

Every upload makes one choice:

- **Credit required.** Every post shows the photographer's credit.
- **Credit not required.** Posts may show the credit, but don't have to.

The post studio enforces the choice. On a credit-required photo the credit line is always drawn
on the image: you can restyle the post around it, but you can't turn it off. On a
credit-not-required photo it's a switch. Either way the studio offers a caption line to copy,
such as `Photo: @JennaPhotos`.

The release version and the credit choice are **locked when you upload**. If you picked the
wrong one, ask an officer to take the photo down, then upload it again.

The photographer's **name** is different: if it's misspelled or the photographer wants a
different name or handle, an officer who manages the photo can fix it with **Correct credit**
(see *Fixing a credit* below). That never changes whether credit is required.

### Nobody else gets anything

The release covers Amtgard and its groups, and no one else. The ORK's source code is open
source, but the photos in this library are **not** part of that code and are not covered by its
license. Anyone who runs their own copy, fork or other installation of the ORK gets **no rights**
to these photos, and neither does anyone who simply comes across a copy of one.

---

## Who can use the library

The library has three kinds of user at each kingdom, principality and park:

| Role | Who | What they can do |
|---|---|---|
| **Manager** | Officers of that kingdom or park with create authority (the same authority that adds players); ORK admins everywhere | Everything members can do, plus: grant and remove access, work the share and takedown queues, edit and take down photos their group owns or has accepted |
| **Member** | Players a manager has added on the **Access** page, such as your social media volunteer | Browse and search, upload, use the studio, ask to share their own photos up, edit their own photos' title, description and tags, report a photo |
| Everyone else | | Nothing. The library is not public, and players without a role don't see the Marketing button |

If you have a role at more than one place, the **Library for** menu in the header switches
between them. The place you're working in decides which photos you see and which heraldry the
studio puts on your posts.

### Turning it on

The photo library is **off** until someone turns it on:

- a kingdom's or principality's managers turn it on for their kingdom from **Admin Tasks →
  Marketing (IMP)** on the kingdom page, which opens the **Access** page with the switch;
- parks follow their kingdom (or principality): when it turns the library on, its parks have it
  too, and a park can't turn it on by itself;
- ORK admins turn on the Amtgard-wide library from the Admin panel.

Once it's on, a **Marketing** button appears on the kingdom and park pages for everyone with a
role there. Turning it off hides the button and closes the library for that kingdom and its
parks; nothing in it is deleted.

**Server admins:** before the library is turned on anywhere, read the deploy runbook,
`docs/imp-deploy.md` in the ORK source code (it isn't shown in the app). It covers the
migration, the server settings the app image must be rebuilt for, photo storage and backups, and
the legal review the Amtgard Media Release needs before anyone turns IMP on in production.

---

## Uploading

Open **Upload** and fill in the form top to bottom. A line under the **Upload photo** button
lists anything still missing. If you press it early, the ORK says what's left and takes you to
the first thing to fill in.

1. **Photo.** JPEG, PNG or WebP. Photos must be **5 MB or smaller**; if yours is bigger, the
   ORK shrinks it in your browser before it uploads and tells you it did. Tap the subject of
   the photo to set its focal point: the studio centers its crops there.
2. **Details.** A short title, an optional description, and tags. Start typing a tag to pick
   one already in use; press **Enter** to add it, or to create a new one if nothing matches.
   A photo can have up to 20 tags.
3. **Photographer.** *I took this photo* uses your ORK persona as the credit unless you type
   something else, such as your social handle; the form shows the credit posts will carry before
   you upload. *Someone else took it* needs the photographer's name or handle.
4. **Amtgard Media Release.** Choose **Credit required** or **Credit not required**.
5. **Confirm.** Tick all four statements: you have the photographer's permission, everyone in the
   photo agreed, no one in it is under 18, and you grant the release with the credit choice
   above.

The ORK removes the photo's hidden data (including GPS location) when it saves it. It keeps a
record of who uploaded it, when, under which release version and with which credit choice.
Each person can upload up to 60 photos in a day; if you reach that, the form tells you to try
again later.

---

## Sharing a photo up

A photo belongs to the place it was uploaded to, and it **flows down** on its own: an Amtgard
photo can be used by every kingdom and park, and a kingdom photo by that kingdom's parks.

Going **up** takes approval, one rung at a time:

1. park → its kingdom (or principality)
2. principality → its parent kingdom
3. kingdom → Amtgard-wide

The uploader, or a manager of the highest place the photo has reached, opens the photo and
chooses **Request share up**. The request goes to the **Queues** page of the place it's entering,
where that place's managers approve or reject it; ORK admins approve Amtgard-wide shares. A
rejection carries a reason the uploader can see, and the photo can be put forward again later.

While a request waits, the photo stays usable everywhere it has already reached. Once approved,
every place below the new rung can use it too. The place that uploaded it keeps its edit and
takedown rights.

---

## Using a photo outside the ORK

Photos you download from the studio are yours to post on your group's official channels:
Facebook, Instagram, Discord, your website, a flyer for your event. Keep within the release:

- promote Amtgard and its events; don't sell the photo or hand it to an outside business;
- keep the credit on credit-required photos, and add the caption line where the platform has one;
- don't edit a photo in a way that misrepresents or demeans someone in it.

Downloads can't be called back. If a photo is taken down later, the library stops offering it
for new posts, but posts already made stay up unless their owners remove them.

---

## Takedowns

There are two ways to pull a photo, and both start from the photo's details in the library.
Which button you see depends on your role.

- **Take down** removes the photo at once, everywhere. You see it if you're a manager (an
  officer with create authority, or an ORK admin) of a group the photo belongs to: the group
  that uploaded it, or a group it was shared up to and approved by. Choose a reason and add a
  note.
  - If someone **outside the ORK** asked for it (the photographer, a person in the photo, a
    parent), tick **On behalf of someone outside the ORK** and give their name, how to reach
    them if you have it, and the day they asked. That's kept with the takedown record.
- **Report** is for everyone else who can see the photo, including officers of a group the
  photo only reached by flowing down (a kingdom photo seen from a park, for example). It asks
  what's wrong:
  - a pictured person didn't consent;
  - the photographer didn't permit this;
  - a minor appears;
  - inappropriate;
  - other (tell the reviewers what's wrong).

  The first three **hide the photo everywhere immediately** until a manager reviews the report.
  The others leave it visible while the report waits.

Reports go to the **Queues** page of the group that owns the photo and of any group it was
shared up to; ORK admins can act on every queue. A report on a photo a park owns (and hasn't
shared up) lands in **that park's** queue, not the kingdom's: kingdom officers review it by
opening the park's library and its **Queues** page. The reviewer either **reinstates** the photo or
**removes** it. A removed photo's files are deleted for good; the record of what happened is kept.
You can follow your own reports under **My reports** in the library.

Waiting requests show as a red number on the **Queues** tab and on the **Marketing** button of
the kingdom or park page, so managers can see at a glance that something needs a decision.
The number counts share requests and open reports together.

Some extra care applies to the three reasons that hide a photo (consent, photographer, minor):

- **A note is required to reinstate.** Say how you checked; the person who reported it sees
  your note under **My reports**.
- **You can't reinstate it if you uploaded the photo or filed the report yourself.** Another
  manager has to decide (ORK admins are the exception). The attempt is logged, and the message
  says where the report waits:
  - **A park officer's own upload** goes up to the **kingdom's** queue as well, marked
    **From {park}**, since the park's officers may be the only ones who'd otherwise see it. A
    kingdom officer opens the photo from there (it opens in the park's library) and decides.
  - **Anything else** waits in the queue of the group that owns the photo, for one of its
    other officers. ORK admins can decide any report.
- **The uploader doesn't see who reported their photo.** If you uploaded it, the queue shows
  "Reporter hidden" instead of a name.

### Fixing a credit

If the photographer's name on a photo is wrong, a manager who could take the photo down can
choose **Correct credit** on it instead. Type the right name or handle and say why it's
changing; the ORK keeps the old name, the new one, who changed it and when. Posts made from then
on show the new credit. Posts already downloaded keep the old one. The credit choice (required
or not) can't be changed this way or any other way.

---

## The post studio

Open a photo and choose **Make a post**, or open **Studio** and pick a photo from the strip on
the left (it has its own search). The preview is in the middle and the tools are in the
sidebar on the right; on a phone they sit in a bar under the preview and open as a sheet.

### Working on the preview

- **Drag** the photo to move it; **scroll** or **pinch** to zoom.
- **Tap the title** on the preview to type it, or **tap the shield** to move it to the other side.
- With the preview selected, the **arrow keys** move the photo (hold **Shift** for bigger
  steps), **+** and **−** zoom, and **Enter** edits the title.
- **Undo** and **Redo** sit above the preview (or press **Ctrl/Cmd+Z** and **Shift+Ctrl/Cmd+Z**).
  **Reset all** starts the post over.

### The tools

- **Size.** Sizes come in three groups: **Posts** (Instagram square, portrait and landscape,
  Story / Reel, Facebook / X landscape, Pinterest), **Covers & banners** (Facebook page, event
  and group covers, X header, LinkedIn, YouTube and Discord banners) and **Profile pictures**.
  The studio keeps text clear of the parts each platform covers, such as a profile photo on a
  cover or the buttons down the side of a Story. Under the preview, a strip shows **every size
  in the group** at once; a warning mark means some text didn't fit at that size (point at it
  to see what). Tap a size in the strip to switch to it.
- **Layout.** How the words sit on the photo: a lower-third banner, a top banner, a side panel,
  a crest title card, an event card (title, date, place), an award card (rank, name, award), a
  corner tag, a split photo-and-color layout, a badge watermark, or no frame. The layout shows
  only the text fields it uses, plus the band height for banner layouts and the credit control.
- **Photo.** How the photo fills the size: **Fill** (crop to fit; drag to move), **Whole,
  blurred edges** or **Whole, color edges** (shows the whole photo with the space around it
  filled). Flip, rotate and reset the crop here; these apply to the current size only.
- **Shield.** Your kingdom's or park's own heraldry. Choose its size, where it sits (on the
  band, rising above it, or in the corner), a backing (none, ring, disc or plate) and a shadow.
  **Show the group name** writes your group's name next to it; turn it off when the heraldry
  already carries the name.
- **Look.** Original, Sepia, Black & white, Tint or Duotone, with sliders for vignette, warmth,
  saturation, brightness and contrast. A **scrim** darkens part of the photo so words on it stay
  readable. **Reset the look** puts everything back.
- **Font.** The typeface for the title and the words on the post.
- **Banner color.** Solid, tone on tone, fade into the photo, or two colors with a direction.
  Pick from the heraldic **tinctures**, from **your heraldry's own colors**, or any color you
  like. **Back to navy** returns to the default.
- **Border.** None, a thin line, a double line or a mat, in the banner color, white or black.
- **Alt text.** A description of the post for people who use screen readers: what's in the
  photo, then the words on it. Edit it if you like, then **Copy** it into the platform's alt
  text (image description) field when you post.
- **Make a post for…** lists your upcoming events; picking one puts the event's name, date and
  place on the post.

### The credit on a post

- On a **credit-required** photo the credit is always on the image. The Layout tool shows it
  with a lock.
- On a **credit-not-required** photo, **Show the credit** in the Layout tool turns it on or off.
- When space is tight, the studio keeps the credit readable and whole: it drops the group name
  or moves the credit to the other side before it would shrink the credit too far.
- **Profile pictures** are too small for anyone to read the credit, even though it's still on
  the image. When the photo needs credit, put `Photo: …` in your bio or the post as well; the
  studio reminds you.
- The **Caption for your post** box under the preview has the credit line to paste with the
  image. **Copy** puts it on your clipboard.

### Getting the image out

- **Download** saves the current size as a JPEG.
- **Download all sizes** saves every size in the current group as one zip file.
- On a phone or tablet that can share files, **Share** gets the image ready and then
  **Share now** opens your device's share sheet, so you can post straight to Instagram or
  Facebook. If you change the post in between, choose **Share** again.
- After each one the studio shows a short confirmation with the caption to copy.

Nothing you make in the studio is saved on the ORK. A refresh starts over.

---

## Questions

| Question | Answer |
|---|---|
| I don't see the Marketing button. | The photo library isn't turned on for your kingdom, or you don't have a role there. Ask an officer of your park or kingdom to add you on the Access page. |
| My upload says "Photos must be 5 MB or smaller." | The ORK couldn't shrink it enough in your browser. Export a smaller copy and try again. |
| Can I change the credit on a photo? | A manager can fix the photographer's name with **Correct credit**. Whether credit is required is locked at upload; to change that, have it taken down and upload it again. |
| Someone outside the ORK wants their photo removed. | A manager of a group the photo belongs to can take it down directly and record who asked. Anyone else can report it and choose the reason that fits; the photo is hidden at once for consent, photographer and minor reports. |
| Why can't I reinstate a photo I uploaded? | For consent, photographer and minor reports, someone other than the uploader or the reporter has to decide. If you're a park officer and uploaded it to your park, the report also goes to your kingdom's queue for a kingdom officer; otherwise another officer of the group that owns the photo (or an ORK admin) decides. |
| Why can't I add more tags? | A photo can have up to 20 tags. Remove one to add another. |
| Can a park in another kingdom use our photo? | Only once it has been shared up to Amtgard-wide. Until then it stays with your kingdom and the places below it. |
| Can a fork or another ORK server use these photos? | No. The release grants nothing to anyone outside Amtgard. |
