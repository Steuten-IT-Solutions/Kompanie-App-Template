---
titel: Manage public events
---
Here you create, change and delete the public events of {kompanie.name}. Everyone sees these events in the app, even without logging in.

![Manage public events with the button for adding and the list of upcoming events](bild:termine-pflegen)

## How to open this page
Tap **{bereich.events}** at the bottom and then **Manage public events** at the top.

## What you see here
- **‹ To the events**: back to **{bereich.events}**.
- **+ Add public event**: opens the form for a new event.
- **Upcoming and public**: all upcoming events with date, time and location, each with the round icons **Edit** (pencil) and **Delete** (bin).

## Step by step
### Add an event
1. Tap **+ Add public event**.
2. Enter **Title** and **Date**. Both are required.
3. If the event lasts several days, enter the last day under **Until (optional)**.
4. If needed, enter **Start (optional)** and **End (optional)**. Without a time the event counts as all-day. An end also needs a start.
5. Add **Location**, **Description** and a **Link (optional)** if you like. The link must start with http:// or https://.
6. To add files to the event, e.g. a flyer or directions, tap **Attach file** under **Attachments** and choose one or more files. **×** takes a file out again.
7. If the document is already under **{bereich.documents}**, tap **Choose document** under **{bereich.documents}**, tick the documents and tap **Apply**. **×** takes one out again. The field only exists if you can see {bereich.documents} yourself.
8. Tap **Save**. “Event created” appears.

![Filled-in “New public event” form](bild:termine-pflegen-formular)

### Change an event
1. Tap **Edit** next to the event. The **Edit event** form opens at the top.
2. Change the details. Under **Attachments** you add files, under **{bereich.documents}** linked documents; **×** takes them out.
3. Tap **Save**. **Cancel** leaves everything as it was, the files too.

### Enter an event in English too
If the admin has switched on English under **Settings → Languages**, an admin enters the title, location and description in English there, in the **Translations** section in the **Upcoming events** group. The form only shows a note with a link to it. The group shows events from today on; past ones drop out.

Those using the app in English see the event in this version, including in the notification. Anything left empty appears in German, with the note *Partly only available in German* on the opened event. Date, time and link apply to all languages. In this form you always edit the German version, even if you use the app in English yourself.

### Delete an event
1. Tap **Delete** next to the event.
2. Confirm. The event is gone immediately.

## Good to know
- A linked document becomes public: anyone who can see the event can open it there, also without logging in, even if it is only internal or restricted under **{bereich.documents}**. The form warns about this with **Becomes public** as soon as you choose a document. The app shows it in the event before the attached files. If you change the document under **{bereich.documents}** (new version), the event shows the new version right away. If you delete it there, it disappears from the event too.
- Past events disappear from the list by themselves.
- Anyone who can see a public event can see its files, also without logging in. So only attach what may be public; internal files belong to an event in the internal calendar. Any file up to 20 MB is allowed (less if the server accepts only smaller files). If you delete the event, its files are gone too. There is no notification for files. The files don’t appear on the website, only in the app.
- If {kompanie.name} also uses its internal calendar, logged-in {rolle.member} accounts and people with the internal calendar (e.g. candidates) see that calendar under **{bereich.events}** instead. So enter public events that they should see as well there too. The internal events don’t come from here but from that calendar.
- Those who have switched on notifications for {bereich.events} and see the public events (e.g. guests) get “{bereich.events}: new” for a new event. If you later change date, time or location, “{bereich.events}: changed” follows. Changes only to the title or description don’t trigger a notification, and nothing is sent for past events.

> **For advanced users:** if the app runs via a WordPress website, the shortcode `[kompanie_termine]` also shows the public events on the website.

## See also
- [{bereich.events}](seite:termine-und-kalender)
- [Notifications](seite:benachrichtigungen)
