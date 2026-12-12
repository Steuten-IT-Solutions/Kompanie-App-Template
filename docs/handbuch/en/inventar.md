---
titel: "{bereich.inventory}"
---
In the {bereich.inventory} you keep track of what the company owns, how much of it there is and where it is kept. Here you create items, change quantities and move them to another place.

![The {bereich.inventory} with an opened item and its places](bild:inventar)

## How to open this page
Tap **Admin** at the bottom and then the **{bereich.inventory}** button. If this is the only button in the admin area, the {bereich.inventory} opens straight away.

## What you see here
- **+ Add entry**: opens the form for a new item.
- **Reservations**: shows all reservations, sorted into “To collect today”, “Overdue”, “Upcoming”, “Issued” and “Not collected” (see “Reserve an item for a member” below).
- **Full history**: shows all changes in the {bereich.inventory} (see [History in the {bereich.inventory}](seite:inventar-verlauf)).
- **Search {bereich.inventory} …**: finds items by name, location, category or note. With a search, all hits are open.
- **The list**: each row is an item with the total across all places, e.g. “18 pieces”. Below it is the location, “in 2 places” or “no stock” when nothing is at any place right now.
- **Tap an item**: opens it. You see the quantity, category and note per place.
- **Reserve**, **Add place**, **Edit material** and **Delete material** (bin, only when nothing is left and nothing is issued): buttons for the whole item, at the top of the opened row.
- **−** and **+**: change the quantity at this place by 1.
- **Move**, **Issue**, **Edit** (pencil), **History** (clock), **Delete** (bin): buttons for the entry at this place.
- **Issued to**: shown below the places when members have some of this item, per person with quantity, date and note. The item’s row then says e.g. “3 pieces in stock · 12 pieces issued”. If it came from a reservation, “back by” with the date is shown and, once that has passed, **overdue**.
- **Reserved for**: shown below the places when something is reserved for members, per person with period, quantity and note. The item’s row then says e.g. “in 2 places · 1 reserved”.

## Step by step
### Create an item
1. Tap **+ Add entry**.
2. Enter the **Name** and the **Location**. Both are required.
3. Enter the **Quantity**. If left empty, 0 applies. Decimals work too, e.g. 2.5.
4. If needed, enter **Unit** (e.g. pieces, kg, m), **Category (optional)** and **Note (optional)**.
5. If needed, add a **Reason**, e.g. “Donation”. It appears in the history.
6. Tap **Create**.

![The form for a new entry, filled in](bild:inventar-anlegen)

For name, location, unit and category the app suggests what already exists. If the item with this name and unit already exists, the app says so: the entry is then added as another place of the existing item. If you write a known location only with different upper or lower case, the app uses the known spelling.

### Item at another place
1. Open the item and tap **Add place**.
2. Enter the **Quantity** and the **Location**, and a note and reason if needed.
3. Tap **Create**.

### Edit an item
**Name**, **Unit** and **Category** belong to the item. If you change them, this applies to all places and to everything issued.
1. Open the item and tap **Edit material**.
2. Change what is needed and add a reason if needed.
3. Tap **Save**.

If another item with the same name and unit already exists, the app reports this, and nothing changes.

### Change the quantity
1. Tap the item to open it.
2. At the right place, tap **−** or **+**.

For larger changes, tap **Edit** at the place, enter the new **Quantity**, add a reason if needed (e.g. “Stocktake”) and tap **Save**.

### Move an item
1. Open the item and, at the place it leaves, tap **Move**.
2. Enter the **Quantity**. Everything kept there is preset.
3. Enter the **Destination**.
4. Add a **Reason (optional)** if needed.
5. Tap **Move**.

![The form for moving, filled in](bild:inventar-umlagern)

### Issue equipment to a member
1. Open the item and tap **Issue** at the place it comes from.
2. Choose the person under **To**.
3. Enter the **Quantity** and, if it wasn’t today, the date under **Issued on**.
4. Enter a note if needed, e.g. “Size 52” or “Sabre no. 12”.
5. Tap **Issue**.

The quantity is taken from this place. The person sees their equipment under **My area → My equipment**.

If the item is reserved and there would not be enough left for the reservations after issuing, the form shows a warning with the quantity that is still available. You can still issue it.

### Reserve an item for a member
A reservation keeps an item free for a member on whole days, e.g. for a festival in three weeks. The item is reserved across all places; you choose the place only when issuing.
1. Open the item and tap **Reserve**.
2. Choose the person under **For**.
3. Enter the first and last day under **From** and **To**. For one day, enter the same date twice.
4. Enter the **Quantity**. Below it, the app shows what is available in this period.
5. Enter a note if needed, e.g. “Size 52” or “Summer festival”.
6. Tap **Reserve**.

If not enough is available in the period, the app reports “Only … available in this period.” and there is no reservation. Available is what is at all places together, minus what is already reserved or issued from a reservation on any day of the period. What was issued without a reservation is no longer at the place and so doesn’t count anyway.

You change a reservation with **Edit reservation** (pencil) and remove it with **Cancel** (bin), both under **Reserved for** or under **Reservations**. The person sees the reservation under **My area → My equipment**. There are no notifications for it.

### Issue a reservation
From the first day of the reservation, it shows **to collect today** and the button **Issue now**.
1. Tap **Issue now** at the reservation.
2. The app suggests how much comes from which place. Change the quantities per place if it comes from somewhere else. Together it can be at most the reserved quantity.
3. Tap **Issue**.

The quantity is taken from the places and appears under **Issued to**, with the last day of the reservation as “back by”. Until it is back, it stays taken for other reservations, even after that date. If a reservation is not issued by its last day, it is listed under **Reservations** as “Not collected” and is free again.

### Take equipment back
1. Open the item and tap **Take back** next to the person under **Issued to**.
2. Everything they have is filled in; change the **Quantity** for part of it.
3. **Return to** shows the place it came from. Change it if it goes somewhere else.
4. Tap **Take back**.

If the same item is already at that place, the quantity is added there; otherwise a new entry is created.

### Delete an entry
1. Open the item and tap **Delete** at the place.
2. The app asks for a reason. You can leave it empty.
3. Confirm with **OK**.

The item itself stays in the list, even when nothing is left at any place. To remove it completely, tap **Delete material** (bin next to **Edit material**). This only works when nothing is left at any place and none of it is issued or reserved.

## Good to know
- **View only:** with the permission **See {bereich.inventory} with storage locations and history** but without the permission to change, you see the list, the places and the history. **+ Add entry**, **−**, **+**, **Move**, **Reserve**, **Edit** and **Delete** are then missing. You still see the reservations.
- An entry has exactly one location. If the same item is in two places, these are two entries that belong to the same item. Different units are different items, e.g. “Cord” in pieces and in metres.
- The quantity is 0 or more, with at most three decimal places. Below 0 is not possible; if less than 1 is there, **−** is locked.
- When moving: if the destination already has the same item, the quantity is added there. Otherwise a new entry is created at the destination.
- If you move everything, the entry at the old place disappears. If there is nothing of it at the destination yet, only its location changes.
- You can’t move more than there is. The destination must be a different place. The app reports this, and nothing changes.
- If you change the location under **Edit** at a place, you only correct the detail. Nothing is merged with the same item at the new place; use **Move** for that.
- Every change appears in the history, even for deleted entries.
- Issuing is recorded with the entry it came from, taking back with the entry it went back to. Both also appear in the change log.
- You can issue to all accounts except guests and former members. If someone who still has equipment or open reservations is marked as former, the app points this out. If an account is deleted, the issued equipment stays with the name and “account deleted” so nothing disappears from the stock.
- There are no sizes, item numbers or deposits; put such things in the note.
- Only people with one of the two {bereich.inventory} permissions see the {bereich.inventory}. Other {rolle.member} accounts don’t see it.

## See also
- [History in the {bereich.inventory}](seite:inventar-verlauf)
