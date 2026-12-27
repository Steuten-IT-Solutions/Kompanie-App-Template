---
titel: Connect a WordPress website
---

If your association has a WordPress website, you connect it to the app here. This is done with a small plugin, an extension of WordPress. After that everyone signs in with their website user, also in the app, and the website can show content from the app.

## How to open this page

Tap **Admin** at the bottom, then **Settings** and **WordPress**.

## What you need

- WordPress version 6.2 or later and PHP version 8.1 or later.
- An account as {rolle.admin} in the app and one as administrator of the website. Only {rolle.admin}s can connect and disconnect.

## How to proceed

### Connect app and website

1. Tap **Download the plugin “Kompanie-Verbindung”**. Do not unpack the file.
2. In WordPress open **Plugins → Add New Plugin → Upload Plugin**, choose the file, click **Install Now** and then **Activate**.
3. In the app tap **Create code** and then **Copy code**. The code is valid for 30 minutes and only once. Do not give it to anyone.
4. Paste it in WordPress under **Settings → Kompanie-Verbindung** and click **Verbinden**.

WordPress then transfers all users to the app. Anyone who already has an account in the app keeps it if username **and** email address are the same. If a username belongs to a different person in the app, the plugin names it and does not transfer it.

### Show content of the app on the website

Write these shortcodes into the text of a WordPress page:

- `[kompanie_termine]`: the public {bereich.events}
- `[kompanie_kalender]`: the internal {bereich.calendar}, only for signed-in people who also see it in the app. With `[kompanie_kalender anzahl="10"]` you limit the number of events.
- `[kompanie_galerie]`: the {bereich.gallery}
- `[kompanie_aemter]`: the {bereich.offices}
- `[kompanie_mitglieder]`: the {bereich.directory} as a picture gallery

### Disconnect

1. In the app tap **Disconnect** and confirm.
2. The app then handles signing in itself again. All accounts stay. Anyone without their own password in the app sets one via **Forgot password** or gets one from an {rolle.admin}. Sort this out beforehand, also for yourself.

## Good to know

- **Accounts:** New users, names, email addresses and passwords are kept in sync automatically. If you delete a user in WordPress, the app deletes their data.
- **Accounts only in the app:** Anyone without a user on the website cannot sign in while the two are connected.
- **{rolle.admin}s:** Whoever is an administrator of the website is {rolle.admin} in the app. You choose the role of other people in the app or in the WordPress user profile under **Rolle in der App**.
- **{bereich.news}:** If the app had no source yet, {bereich.news} come from the posts of the website after connecting. Anyone who may write {bereich.news} opens the WordPress editor from the app. You can change this under [Set up {bereich.news}](seite:admin-neuigkeiten).
- **Settings:** In WordPress, **Settings → Kompanie-Verbindung** also has the app's maintenance mode, areas, {bereich.calendar} and {bereich.gallery}.
- **Updates:** The plugin comes with the app. After an update of the app, WordPress offers the matching version under **Plugins**.
- **App not reachable:** The website keeps running and shows the most recently loaded public content for up to one day.

## See also

- [Settings](seite:admin-einstellungen)
- [Roles](seite:admin-rollen-und-mitglieder)
