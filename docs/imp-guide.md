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
on the image: you can restyle it, but you can't turn it off. On a credit-not-required photo it's
a switch. Either way the studio offers a caption line to copy, such as `Photo: @JennaPhotos`.

The release version and the credit choice are **locked when you upload**. If you picked the
wrong one, ask an officer to take the photo down, then upload it again.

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
`docs/imp-deploy.md` in the ORK source ([IMP deploy runbook](imp-deploy.md)). It covers the
migration, the server settings the app image must be rebuilt for, photo storage and backups, and
the legal review the Amtgard Media Release needs before anyone turns IMP on in production.

---

## Uploading

Open **Upload** and fill in the form top to bottom. The button stays greyed out until every part
is done.

1. **Photo.** JPEG, PNG or WebP. Photos must be **5 MB or smaller**; if yours is bigger, the
   ORK shrinks it in your browser before it uploads and tells you it did. Tap the subject of
   the photo to set its focal point: the studio centers its crops there.
2. **Details.** A short title, an optional description, and tags. Start typing a tag to pick
   one already in use; press **Enter** to add it, or to create a new one if nothing matches.
3. **Photographer.** *I took this photo* fills in your persona as the credit (change it to your
   social handle if you like). *Someone else took it* needs the photographer's name or handle.
4. **Amtgard Media Release.** Choose **Credit required** or **Credit not required**.
5. **Confirm.** Tick all four statements: you have the photographer's permission, everyone in the
   photo agreed, no one in it is under 18, and you grant the release with the credit choice
   above.

The ORK removes the photo's hidden data (including GPS location) when it saves it. It keeps a
record of who uploaded it, when, under which release version and with which credit choice.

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

- **Managers take it down directly.** **Take down** asks for a reason and a note, then removes the
  photo at once, everywhere. Any manager who can see the photo can do this, so you don't need to
  find the group that uploaded it first. If someone outside the ORK asks you to remove a photo,
  this is how.
- **Members report it.** **Report** asks what's wrong:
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

---

## The post studio

Open a photo and choose **Make a post**, or open **Studio** and pick a photo from the strip.

- **Size.** Instagram square (1080×1080), Instagram portrait (1080×1350), Story/Reel (1080×1920)
  and link landscape (1200×630). Each size keeps its own crop, starting from the focal point.
  Drag the photo to move it; pinch or scroll to zoom.
- **Look.** None, Sepia, Black & White or Tint, with brightness and contrast.
- **Frame.** A lower-third banner with your heraldry, a banner with a larger crest, a corner
  watermark, or no frame. Tap the banner to type your title. Banners start navy; pick any color
  or a two-color gradient. The badge is your kingdom's or park's own heraldry.
- **Make a post for…** lists your upcoming events; picking one fills in the title with the
  event's name and date.
- **Download** saves the current size as a JPEG. **Download all sizes** saves all four in a zip.
  On a phone, **Share** opens your phone's share sheet so you can post straight to Instagram or
  Facebook.

Nothing you make in the studio is saved on the ORK. A refresh starts over.

---

## Questions

| Question | Answer |
|---|---|
| I don't see the Marketing button. | The photo library isn't turned on for your kingdom, or you don't have a role there. Ask an officer of your park or kingdom to add you on the Access page. |
| My upload says "Photos must be 5 MB or smaller." | The ORK couldn't shrink it enough in your browser. Export a smaller copy and try again. |
| Can I change the credit on a photo? | No. The credit and the credit choice are locked at upload. Have it taken down and upload it again. |
| Someone outside the ORK wants their photo removed. | Any manager who can see it can take it down directly. Members can report it and choose the reason that fits. |
| Can a park in another kingdom use our photo? | Only once it has been shared up to Amtgard-wide. Until then it stays with your kingdom and the places below it. |
| Can a fork or another ORK server use these photos? | No. The release grants nothing to anyone outside Amtgard. |
