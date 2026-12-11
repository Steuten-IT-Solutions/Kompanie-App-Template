---
titel: Edit a list
---
Here you put a list together: title, columns and rows. At the bottom you see it as it will be printed, and print it or download it as a file for Excel.

![A list with title, subtitle, date and print format](bild:liste-bearbeiten)

## How to open this page
Tap **Admin** at the bottom, then **{bereich.lists}**. Tap **Open** next to a list or create a new one.

## What you see here
- **‹ All {bereich.lists}**: back to the overview. If you haven’t saved yet, the app asks whether to discard the changes.
- **List**: **Title**, **Subtitle / note (optional)** (e.g. “Please fill in by Friday”), **Date (optional)** and **Print** (**Portrait** or **Landscape**).
- **Columns**: the list’s columns, in their order.
- **Rows**: who goes into the list, the list’s rows with number and name, and **Sort by**.
- **Filling in**: whether the people of the list fill it in themselves in the app, what they see while doing so and until when. Below it, how many rows are already filled in.
- **Save**: appears at the bottom as soon as you have changed something.
- **Output**: **Download PDF** (arrow pointing down with “PDF”), **Download CSV** (arrow pointing down with “CSV”), **Print** (printer) and below it the preview.

## Step by step
### Set up columns
There are two kinds of columns:
- **Data columns** are filled by the app with the members’ details: No. (counts the rows), name, first name, surname, role, {begriff.rank}, {bereich.titles}, birthday, address (the full address in one column), street and no., postcode, town, country, mobile number, email, {bereich.points} and {bereich.penalties} (open).
- **Empty columns** stay blank for filling in on paper, e.g. “Paid” or “Size”, or people fill them in in the app (see [Fill in lists](seite:listen-ausfuellen)).

1. Under **Data column**, choose the detail and tap **+ Data column**. For a column to fill in, tap **+ Empty column**.
2. Enter a **Heading** if needed. Without its own heading the app uses the data column’s name.
3. Choose the **Width**: **narrow**, **normal**, **wide** or **automatic**. It decides how much space the column gets in the printout. **automatic** makes the column as wide as its longest entry or its heading; the other columns share the rest.
4. If an empty column should have a box in every row, tick **Checkbox to tick**.
5. If people should fill in an empty column in the app, choose the kind under **Filling in**: **in the app: Text** (one line), **in the app: Check**, **in the app: Number** or **in the app: Choice**. For a choice, enter the **Options** below it, one per line (at most 20), e.g. “Sausage” and “Vegetarian”. **on paper** keeps the column blank as before.
6. To change the order, drag a column by the handle on the left (six dots) to the desired position. **Remove** takes a column out.
7. Tap **Save**.

![Columns with heading, width and checkbox to tick](bild:liste-bearbeiten-spalten)

### Bring the members into the list
1. If there are roles without **Internal** (e.g. candidates), choose under **Include in the list** who belongs in the list: **Members** and/or these roles. At least one stays ticked.
2. Under **Rows**, tap **Update members**. The app saves unsaved changes first.
3. The app shows which rows will be added and which deleted. If the list is already up to date, it just says so.
4. Tap **Apply**. **Cancel** leaves everything as it is.

![Update members: the app shows what changes](bild:liste-bearbeiten-zeilen)

### Add your own rows
1. Tap **+ Row** or **+ 5 rows**, e.g. for guests who sign in on the spot.
2. Write a name in the row or leave it empty.
3. Tap **Save**.

You move rows by the handle on the left. **✕** removes a row.

### Share for filling in
1. Set up at least one column to fill in in the app (see above) and bring the members into the list. For people without their own row, e.g. drivers or helpers, add free rows and give them a name like “Driver 1” or leave them empty.
2. Under **Filling in**, tick **Share for filling in**.
3. Under **Visible when filling in**, choose whether everyone sees **the whole list** or **only their own row**.
4. If needed, enter a **Deadline** (date and time).
5. Tap **Save**. Everyone in the list whose entry is missing gets a notification. The list is then under **{bereich.intern}** → **{bereich.lists}**.
6. **Open for filling in** shows the list the way the others fill it in.

### Sort the list
1. Under **Sort by**, choose **Name (surname, first name)** or a data column, e.g. first name, birthday or {bereich.points}.
2. Choose the **Direction**: **ascending** or **descending**.
3. Tap **Sort** and then **Save**.

The app sorts numbers by their value, birthdays by the day in the year (January first). Rows without an entry in the column go to the end.

### Print or download
1. Look at the preview under **Output**.
2. Tap **Download PDF** (arrow pointing down with “PDF”). The app saves the list as a PDF file, without a print dialogue.
3. To print, tap **Print** (printer).
4. Or tap **Download CSV**. You open the file with Excel or another spreadsheet program.

![The output with print buttons and preview](bild:liste-bearbeiten-ausgabe)

## Good to know
- **View only:** without the permission to create and edit, you only see the title at the top and below it **Output** with preview, PDF, CSV and print. You then don’t change title, columns and rows.
- **Update members** creates a row for every {rolle.member} account that doesn’t have one yet, and likewise for the roles you ticked under **Include in the list**. It deletes the rows of accounts that no longer exist or no longer belong. {rolle.guest} accounts and former members never go into the list, roles without **Internal** (e.g. candidates) only if you tick them. The app sorts new members in between the existing ones by surname.
- Your own rows stay when updating. If you remove a member’s row, the next **Update members** creates it again.
- If an account is deleted, its row stays without a name until you update the list. The app points this out.
- Only data columns whose section is switched on and whose details you may see in the app anyway are offered. You only see the role, for example, if you see the admin area’s member list, {bereich.points} only if you may see them (see {bereich.points} of all members). Birthdays only appear in the list if the person has released them for others. They are written out (“9 March”), the year of birth only with the permission **See personal details** (“9 March 1990”). You only see address, mobile number and email with the permission **See personal details**.
- For mail merges or address labels, use the separate columns **Street and no.**, **Postcode**, **Town** and **Country** instead of **Address** and download the list as CSV; each detail is then in its own column. In the CSV the mobile number has 00 instead of + (e.g. 0049 171 1234567) so that Excel takes it over unchanged.
- If someone opens the list who may not see a data column, it stays empty for them, also in the printout and in the file.
- A list has at most 20 columns and 500 rows.
- **Filling in:** the list is shared with the people ticked under **Include in the list**. Everyone enters their details in their own row or, if they have none, in an empty free row, which then belongs to them. If they empty the row again, it is free again. Only those with the permission **{bereich.lists}: change other people’s rows** change other people’s rows; at first only the {rolle.admin}.
- The notification only comes when you share the list for the first time. If you withdraw the sharing and share the list again, no second one comes. 24 hours before the deadline, the app reminds everyone whose entry is still missing; if you change the deadline, it reminds them again for the new one. After the deadline, only those who manage {bereich.lists} can still enter details.
- Entries stay with their row and column when you re-sort and save. If you remove a column or row, its entries disappear with it. If you change the kind of a column or take an option out of a choice, the entries that no longer fit disappear.
- The printout, the PDF and the CSV show the entries. A check is a ticked box in the printout and an “x” in the CSV; without a check there is an empty box to tick on paper.
- A copy takes over the columns and rows, but no entries and no sharing.
- Every entry is in the change log with its old and new value.
- If someone else has changed the list in the meantime, the app doesn’t save but tells you. Reload the list and enter your changes again.
- What is printed and downloaded is the state on the screen, even if you haven’t saved it yet.
- The printout has a bar at the top in the company’s colour with logo, title and subtitle, below it the company’s name, the list’s date and the status (today’s date). The table header is on every page, and the page number at the bottom right. In narrow columns (except No.) the heading is slanted so that longer headings fit too. Columns with names are at least as wide as the longest name.
- The PDF looks like the printout but uses a standard font. Letters it doesn’t know (e.g. “ł”) appear without the accent or as “?”. If that matters, print via **Print** and choose “Save as PDF” there.
- The app suggests the list’s title as the file name.

## See also
- [{bereich.lists}](seite:listen)
