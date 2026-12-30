---
titel: Test system
---

If you run a second app for trying things out next to the real one, you turn it into a test system here. It then no longer sends anything, and the app icon shows you which of the two apps you are looking at.

## How to open this page

Tap **Admin** at the bottom, then **Settings** and **Test system**.

## What changes

While **This app is a test system** is on:

- The app sends **no emails and no notifications**, to anyone. This also applies to **Forgot password** and the test email.
- It still reads from Google Drive but **changes nothing there**. Backups to Google Drive pause as well.
- **Status reports** to the people who look after the app continue if you agreed to them. There the app is marked as a test system. **Bug reports** stay in the test system and can’t be forwarded.
- The **app icon** has a red “TEST” band, on the home screen and in the browser tab.
- A note appears at the top of every page.

## How to proceed

### Turn the test system on

1. Open the app that is only there for testing. Check its address.
2. Turn on **This app is a test system** and confirm. The app reloads.
3. If it is already installed on a phone: Android picks up the new icon by itself after a while. On an iPhone, remove the app from the home screen and add it again (see [Install the app](seite:app-installieren)).

### Turn the test system off

1. Turn off **This app is a test system** and confirm.
2. The app sends emails and notifications again. If you restored a backup of the real app, these are your members’ real addresses.

## Good to know

- **Backups:** the switch only applies to this installation. If you restore a backup of the real app in the test system, it stays on. A backup from the test system does not carry it into the real app. Ideally turn it on **before** you restore the first backup.
- **Anything waiting is discarded:** with every change the app deletes emails and notifications that are still waiting to be sent.
- **Test copy:** if you chose **Nur eine Testkopie** during installation, the switch is already on (see [Installation](seite:admin-installation-eigenstaendig)).
- **WordPress:** if the app is connected to a website, [disconnect it](seite:admin-wordpress) first. A test system cannot be connected.
- **Confidential:** a test system with a backup of the real app contains your members’ real data. Treat it just as confidentially.

## See also

- [Settings](seite:admin-einstellungen)
- [Backup](seite:admin-updates-und-sicherung)
