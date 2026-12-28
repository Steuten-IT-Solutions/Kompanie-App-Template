---
titel: Manage the website
---
Here you set up the website for visitors. It sits at the address of your web space, for example `your-website.com`, while the app stays in the folder below it, for example `your-website.com/app/`. The website needs no login, sets no cookies and loads nothing from other servers. It consists of your own pages from {bereich.pages} that are visible to everyone: one as the start page, the others with their own address and, if you like, in the menu. Your news and public events can be added as well.

## How to open this page
Tap **Admin** at the bottom, then **Setup** and the **Website** button. **‹ Setup** takes you back.

The button exists as soon as the **Website** section is switched on under **Settings → Sections**. It needs the {bereich.pages} section.

## What you see here
- **Address**: whether the entry file is already there and at which address the website can be reached. Depending on the situation there is also the **Create entry file** or **Open website** button.
- **Start page**: which page visitors see first, and the **Header image** above it.
- **Legal notice and privacy**: which pages these are, or that the link from the settings applies. If something is missing, it says so here in red.
- **Contact form**: which email address messages from visitors go to.
- **Other languages**: whether the website is also online in English or what is still missing for that. This section only exists if another language is switched on under **Settings → Languages**.
- **Pages and menu**: all pages of the website in the order of the menu, each with its **Address** and the **In the menu** and **In search engines** checkboxes. Labels show which one is the start page, the legal notice and the privacy policy.
- At the very bottom **Save** for everything together.

## Step by step
### Create the entry file
The entry file is a small file `index.php` in the folder above the app. It only includes the app and doesn’t change with updates.
1. Under **Address**, tap **Create entry file**.
2. The app reports “Entry file created”. Then the website’s address and the **Open website** button are shown.

If another start page is already in this folder, for example your previous website, the app never replaces it. It names the file instead. If the new website should replace the old one, back up the old file at your host, rename or delete it, and then tap **Create entry file**.

If the app may not create files in the folder, it shows the content of the file. Then create a file `index.php` with exactly this content in the folder above the app using your host’s file manager.

### Provide the legal notice and privacy policy
Before your website goes online, it needs a legal notice and a privacy policy. Until both are there, visitors only see a short note with the way to the app. For each of the two you have a choice:
- Under **Legal notice and privacy**, choose one of your pages that is visible to everyone, or
- leave **Link from the settings**. Then the address from **Settings → Legal notice and privacy** applies.

Then tap **Save** at the bottom. The chosen pages can be reached immediately, even if the other one is still missing. The app does not check whether the content is legally sufficient.

### Choose the start page
1. Under **Admin → Setup → {bereich.pages}**, create a page and choose **Everyone, even without logging in** at **For whom?**. For this you need the permission to maintain {bereich.pages}.
2. Here, under **Start page**, choose this page at **Page**.
3. Tap **Save** at the bottom.

### Show a header image
1. Under **Start page**, at **Header image**, tap **Choose image** and choose a picture (JPG, PNG or WebP), ideally in landscape format.
2. Tap **Save** at the bottom.

The picture is shown across the full width at the top of the start page, not on other pages. Depending on the screen, a little is cut off at the top and bottom or at the sides; put what matters in the middle. **Replace image** swaps it, **Remove image** takes it away.

### Set up more pages and the menu
1. Under **Pages and menu**, choose a page at **Add page**. You can choose from all pages that are published, visible to everyone and not yet on the website.
2. At **Address**, enter what the page should be called, for example `history` for `your-website.com/history`. Lowercase letters without umlauts, digits and hyphens are allowed. If you leave the field empty, the app makes the address from the title, so “About us” becomes `about-us`.
3. Tick **In the menu** if the page should appear in the menu at the top. Without the tick, it can be reached via its address or a **Button with link** on another page.
4. Drag the pages by the handle on the left into the order the menu should have.
5. Tap **Save** at the bottom.

The bin takes a page off the website. It stays in the app. The start page, legal notice and privacy policy cannot be removed while they are chosen above.

### Show news and events on the website
1. Under **Pages and menu**, at **Add page**, choose **News (list of news)** or **Events (list of public events)**.
2. Set address, checkboxes and order as for any other page. Without an entry of your own, they are at `/aktuelles` and `/termine`.
3. Tap **Save** at the bottom.

Both lists stay up to date by themselves. The news page shows the posts from {bereich.news}, latest first, ten per page. The events page shows the upcoming events from {bereich.events}. Every post and every event has its own page with its own address that you can send to others. The page of an event has the time, the place with a map, the description and attachments; with **Add to calendar**, visitors copy it to their own calendar.

Visitors only see what guests see in the app, too. Internal events and members-only blocks are missing. If guests are not allowed to see {bereich.news} or {bereich.events}, or the section is off, it can’t be chosen. If that changes later, the page disappears from the website and there is a note here.

For the start page, {bereich.pages} has the blocks **Latest posts** and **Upcoming events**.

### Show albums on the website
The **Album** block in {bereich.pages} shows a few photos from an album. When visitors tap it, the album opens on the website with all its public photos and videos. They never see internal photos; an album with only internal photos does not exist there.

If visitors should find all albums, choose **Gallery (albums with public photos)** at **Add page**. The page shows all albums with public photos, sorted by year. Without an entry of your own, it is at `/galerie`.

Photos often show people. The gallery and its albums therefore ask search engines not to list them. You change that with the **In search engines** checkbox at the gallery. Only make photos public that you are allowed to publish.

### Offer a contact form
With the contact form, visitors write to you directly, without your email address being shown on the website. It needs sending email: if that is not set up yet, there is a note here pointing to **Settings → Email**.
1. Under **Contact form**, at **Messages go to**, enter the address that you read regularly.
2. Under **Pages and menu**, at **Add page**, choose **Contact (contact form)**. Without an entry of your own, the page is at `/kontakt`.
3. Tap **Save** at the bottom.
4. Mention the contact form in your privacy policy: name, email address and message are sent to you by email. To prevent abuse, the app also counts the messages per sender and hour. For this it briefly stores a value that it calculates from the IP address, not the IP address itself.
5. Open the page and send yourselves a message. That way you see whether it arrives.

The message arrives as an email from the app’s sender address. If you reply to it, the reply goes to the visitor. The app does not check whether their address is correct. It does not store the message either; it is only in your mailbox.

Against spam, the form only accepts messages with at most two links, five per sender and hour, and 100 per day in total. This cannot prevent spam completely.

### Keep pages out of search engines
With **In search engines** ticked, you allow search engines such as Google to list a page. Without the tick, the page asks them not to. This only takes effect once the search engine visits the page again, and only if it respects the request; anyone can still read the page. Pages with the **Contacts** block don’t have the tick by default because they show people. If you want such a page in search engines anyway, tick it.

### Offer the website in English
1. Under **Settings → Languages**, switch on **English**.
2. There, in the **Translations** section under **{bereich.pages}**, translate the title and the texts of the start page, the legal notice and the privacy policy. If the link from the settings applies for the legal notice or privacy policy, it also counts for the English website.
3. Translate the other pages that visitors should be able to read in English.

Both need the permission for the settings; without it, you can see here under **Other languages** what is still missing.

A page exists in English as soon as its title is translated, even if the English title is the same. So translate the texts first or everything together: visitors see whatever is still missing in German, with a note at the top of the page. Pages without an English title are missing from the English menu; a button with a link then leads to the German page.

As soon as the start page, legal notice and privacy policy are there, the English website goes online by itself, for example at `your-website.com/en`. The header of every page then has the switch between **Deutsch** and **English**. The app makes the English address from the English title, so “About us” becomes `/en/about-us`. Under **Pages and menu** you can change it at **Address in English**.

### Set up short addresses
Short addresses such as `your-website.com/history` need rules for the web server. Together with the entry file, the app sets them up by itself and checks whether they work. If they don’t, the pages have addresses such as `your-website.com/?page=history`; that works on every server. Under **Address** there is then a note with the **Check short addresses** button.

If there is already a file `.htaccess` in the folder above the app, the app never changes it. In that case open **Set up short addresses by hand**, add the lines shown to the file using your host’s file manager and tap **Check short addresses**.

## Good to know
- Visitors first see the language of the address they open. The website doesn’t redirect anyone based on their browser’s language.
- The website shows the pages as guests see them in the app. Members-only blocks are missing there, as are polls.
- Drafts are never on the website. If a page should only be there and not in the app, choose **Only on the website** under **Where is the page shown?** when editing it under {bereich.pages}.
- If you change a page under {bereich.pages}, the website shows the change immediately.
- If you set the start page to **Members only** or delete it, the website only shows a short note with the way to the app. This page then tells you to choose another page.
- If you set another page of the website to **Members only** or withdraw it, it disappears from the website and the menu. It stays in the list here, with a note. A deleted page drops out by itself.
- A **Button with link** to one of your own pages, for example `#/seiten/3`, leads to the address of that page on the website if it is there, otherwise to the app.
- If the posts in {bereich.news} come from another website or a feed, the news page only shows the list without pictures. Each entry then leads to the original.
- If you remove the address for the contact form, or sending email is no longer set up, the page is missing on the website. There is then a note here.
- On the English website the lists are called **News** and **Events**. Whatever is not translated appears in German, on its own page with a note.
- If the title of a post or event changes, the old address forwards to the new one. The page of a past event can still be opened, with a note; it is no longer in the list.
- Buttons to `#/news` and `#/termine` lead to these lists on the website if they are there, otherwise to the app.
- If you change the address of a page, the old one no longer works. Links from outside then lead nowhere.
- Pages with the **Contacts** block show people. By default, search engines are therefore asked not to index them, see above.
- The footer of every page has the legal notice, the privacy policy and the way to the app.
- If the **Website** section is off, the website’s address forwards to the app.
- If you have booked only the website, without the app, the way to the app is missing everywhere, also in the note before the start. The website leaves out buttons and links that would otherwise lead to the app. You still maintain it here; only people you give it to know the address of the admin area.
- The **Status and updates** page under **Settings** shows whether the website can be reached, whether the legal notice and privacy policy are there and whether it has a start page. Once a day the app also checks whether the short addresses still work.
- The website only exists in the standalone version. With WordPress you keep maintaining your pages in WordPress.
