---
titel: My account
---
Your account holds your name, your role, your email address, your mobile number and your address. Here you set up notifications and the appearance, change your password and log out. As a {rolle.member}, you also enter your birthday here.

![My account with name, role and the collapsed sections](bild:anmelden-und-konto)

## How to open this page
Tap **My area** at the bottom and choose the **Account** tab at the top. If there is nothing else for you under **My area** (e.g. as a candidate), the account opens directly, without tabs.

## What you see here
Your name and role are at the top. All sections below start collapsed, so you see them all at a glance. Tap the heading of a section to expand it, and tap it again to collapse it. If you come from **Set up signature** on the board or in an email, the **Signature** section is already expanded.

- **Name and role**: your name and your role, e.g. {rolle.member}, and your photo if someone has uploaded one. Anyone allowed to create members can change the photo.
- **Contact**: your email address, mobile number and address, as {kompanie.name} has them.
- **Birthday** (only for {rolle.member} accounts, if {kompanie.name} uses {bereich.birthdays}): your birthday and who sees it.
- **Set up notifications**: what the app notifies you about on this device and, if {kompanie.name} has set up sending emails, by email, including board messages by email (see [Notifications](seite:benachrichtigungen)).
- **Signature**: your sign-off for messages on the board, with text and pictures (for {rolle.member} accounts, candidates and everyone who writes on the board). More on the help page **Signature**.
- **Appearance**: **Same as device**, **Light** or **Dark**.
- **Language** (only if {kompanie.name} has switched on another language besides German): **Deutsch** or **English**. It applies to the app, to emails and to notifications sent to you. You have the same choice with the flag at the top of the header.
- **Subscribe to calendar**: the app's events in your own calendar, see [Subscribe to the calendar](seite:kalender-abonnieren). The card is missing if calendar subscriptions are switched off or you see neither events nor work duties.
- **Install app**: the instructions for getting the app onto your phone. The card is missing if you have opened the app already installed.
- **Change password**: set a new password.
- **Delete account**: delete your account yourself, for good.
- **Log out**: log out on this device.

## Step by step
### Change your email address, mobile number and address
1. In the **Contact** card, tap **Edit**.
2. Enter the new **Email address** or **Mobile number**. For the mobile number, choose the country on the left (🇩🇪 +49 by default) and type the number as usual, e.g. 0171 1234567. An empty field removes the entry.
3. For the **Address**, choose the **Country** (🇩🇪 Germany by default) and enter the **Street**, **No.**, an **Address line 2** if needed (e.g. c/o), the **Postcode** and the **Town**. If all fields are empty, no address is stored.
4. If you have changed your email address, enter your **Current password** to confirm. You don’t need a password for the mobile number and address.
5. Tap **Save**.

The app puts everything into the right form itself: spaces in the email address are dropped, and the mobile number is stored in a consistent format, e.g. +49 171 1234567. In the address, the house number moves into its own field if you write it into the street (“Hauptstraße 5a”), and the postcode is written as usual in that country (e.g. “1234 AB” in the Netherlands). If something isn’t right, it says so directly below the field, for example if the postcode doesn’t match the country; for a mistyped provider such as “gmial.com”, the app suggests the correct address for you to tap. Only you and people with the **See personal details** permission can see these details.

### Enter your birthday
1. In the **Birthday** card, choose the **Day** and **Month**; the **Year** is optional.
2. Use **Show to other members** and **Show age** to decide what others see.
3. Tap **Save birthday**.

Everything else about the switches is on the help page **{bereich.birthdays}**.

### Choose the appearance
1. In the **Appearance** card, tap **Light** or **Dark**. The app then stays that way, even when your device switches (e.g. to dark mode in the evening).
2. With **Same as device** (the initial setting), the app changes along with your device.

The choice only applies on this device and is kept after you log out. You can also switch quickly at the top with the moon or the sun.

### Change your password
1. In the **Change password** card, enter your **Current password**.
2. Enter the new password twice, under **New password (at least 8 characters)** and **Repeat new password**.
3. Tap **Change password**.

![“Change password” card with the three fields](bild:anmelden-und-konto-passwort)

The new password must be at least 8 characters long, differ from the old one and must not begin or end with a space. You stay logged in on this device; on all other devices you have to log in again.

### Set up a second factor
Only in the standalone version, optional and available for every account. Admins should set it up because their account can do everything. The password alone is then no longer enough to log in; the app also asks for a code from an authenticator app.
1. Open the card **Second factor at login**, enter your current password and tap **Set up second factor**.
2. Scan the QR code with an authenticator app on your phone, or enter the key there by hand.
3. Enter the code shown and tap **Switch on**. All other devices are logged out.
4. Save the ten recovery codes in a safe place, for example in a password manager. Each works once, in case you do not have your phone.

Lost your phone and the recovery codes? An admin (for admins, another admin) opens your page in the member administration and taps **Phone lost? Reset second factor**. If there is none, it can be done on the server with `php bin/kompanie.php second-factor-off --login=…`. **Forgotten your password?** does not switch off the second factor. It is not included in backups: after moving to a new server, set it up again.

### View and log out your devices
Only in the standalone version.
1. Open the card **Logged-in devices**. For each device you see the browser and operating system, e.g. “Chrome on Android”, when it was last used and since when it has been logged in.
2. Tap the log-out symbol next to a device, for example if you have lost a phone, or tap **Log out all other devices**.

If you do not recognise a device, log it out and then change your password. The app does not store IP addresses for this.

### Download your data
1. In the **My details** card, tap **Download my data**.
2. The browser saves a file `meine-daten-<date>.json` with everything the app has stored about you: account, roles, birthday, photo and your entries (e.g. {bereich.points}, attendance, answers in polls). This is your right of access under the GDPR (Art. 15).

### Delete your account
Only you delete your account; the app never deletes it by itself, not even after you leave.
1. Expand the **Delete account** section and read what is deleted and what stays.
2. If you want a copy of your data first, download it under **My details**.
3. Enter your **Current password** and tap **Delete account**. Confirm the question. This cannot be undone.

Your username, password, email address, settings, notifications and personal details are deleted, e.g. address, mobile number, birthday, {bereich.penalties} and attendance. If you are a {rolle.member}, the app records you as having left as of today, and your current offices end. For the chronicle, your name, photo, joining and leaving dates, offices, {bereich.points}, {begriff.rank} and {bereich.titles} stay. If you do not want that either, contact {kompanie.name}. If you were never a {rolle.member}, your account disappears completely.

> **For advanced users:** In the WordPress version, your website user (login and email address) stays. An administrator of the website deletes it. Website administrators cannot delete their account in the app.

### Log out
1. Tap **Log out** at the very bottom.
2. The app logs you out and deletes the data it has stored on the device.

## Good to know
- Logging out needs an internet connection. Without a network, everything stays as it is.
- After logging out, your account no longer gets notifications on this device.
- Forgotten your password? See [Log in](seite:anmelden). An {rolle.admin} of {kompanie.name} (or anyone allowed to create members) can also give you a new starting password.
- As an {rolle.admin}, you won’t find the app’s settings here but under **Admin**.

## See also
- [Subscribe to the calendar](seite:kalender-abonnieren)
- [Log in](seite:anmelden)
- [Connect an AI assistant](seite:ki-assistent-verbinden)
- [Notifications](seite:benachrichtigungen)
- [Get the app on your phone](seite:app-installieren)
