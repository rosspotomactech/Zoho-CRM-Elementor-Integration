# Zoho CRM Integration for Elementor Forms

**Version:** 1.1.1

**Tested up to:** WordPress 7.1.5

**Requires PHP:** 7.4

**Author:** [Potomac Technologies, LLC](https://potomactech.net)

## Overview

Zoho CRM Integration for Elementor Forms is a WordPress plugin that connects Elementor Pro forms to the **Zoho CRM REST API (v8)**. It adds a **Zoho CRM** option to the Elementor form widget's "Actions After Submit", which creates or updates a Zoho CRM record each time the form is submitted.

Each form chooses its own Zoho module, maps form fields to Zoho fields from a dropdown, and can add tags, a note and uploaded files to the record. Tags and sending can depend on the visitor's answers. Every submission is recorded in an activity log, and failed submissions can be resent from the WordPress dashboard.

A step-by-step setup guide with screenshots is available as a [PDF](docs/guide.pdf) and as [HTML](docs/guide.html) (download the `docs` folder to view it with its images).

---

## Key features

* **Native form action:** Appears in the Elementor Pro form editor alongside the built-in actions. Several forms on one site can each send to a different module.
* **Any Zoho module:** Leads, Contacts, Accounts, Deals and any other module, including custom modules, that the Zoho API allows records to be created in.
* **Create or update:** Updates the existing record when the email address (or another duplicate check field) is already in Zoho, or always creates a new record.
* **Field dropdowns:** Loads each module's fields from Zoho into the Elementor editor. Required fields are marked, and read-only fields are left out.
* **Flexible mapping:** Each Zoho field can take a form field, a fixed value, or a submission detail (page URL, page title, form name, date, visitor IP address, browser, or all fields as text), with an optional value to use when the source is blank. Placeholder values, and any row marked **Only for new records**, are sent only when the submission creates a record, so they never replace data already in Zoho.
* **Automatic type conversion:** Values are converted to the Zoho field's type, including multi-select picklists (checkboxes), numbers, currency, dates, date-times, booleans and lookups.
* **Tags:** Adds fixed tags to every record and conditional tags based on the visitor's answers (e.g., when "Role" contains "Teacher", add the "Teacher" tag). Tags that do not exist yet are created by Zoho.
* **Send conditions:** Sends every submission, or only when all or any of a set of conditions match.
* **Record owner and assignment rules:** Assigns a specific Zoho user as owner, or applies a Zoho assignment rule.
* **Zoho automation:** Optionally runs Zoho workflow rules, approval processes and blueprints when the record is saved.
* **Notes and attachments:** Adds a note with the submitted fields, and attaches files from File Upload fields to the record.
* **Activity log:** Records every submission with its status, the Zoho record, the data sent and Zoho's response. Failed submissions can be resent with one click.
* **Failure alerts:** Emails an administrator when a submission is not accepted by Zoho, at most once per form per hour.
* **Secure connection:** Uses Zoho OAuth 2.0. The client secret and refresh token are stored encrypted in the WordPress database. All Zoho data centers are supported.
* **Migration from Forms Integrations:** Imports the Zoho connection and integrations from the "Integrations of Zoho CRM with Elementor Form Pro" plugin.
* **WP-CLI commands:** Status, test submissions, field lists, the log and migration from the command line.
* **Automatic updates:** Uses the Plugin Update Checker library to install new releases from this repository through the standard WordPress updater.

---

## Requirements

* WordPress 6.0 or higher with **Elementor Pro** active (the Forms widget is a Pro feature).
* PHP 7.4 or higher with the OpenSSL extension.
* A Zoho CRM account, and a Zoho user with permission to create records in the modules the forms will use. A Zoho CRM administrator is needed to create the API client.

---

## Installation

1. Download [`zoho-crm-elementor-integration.zip`](https://github.com/rosspotomactech/Zoho-CRM-Elementor-Integration/releases/latest/download/zoho-crm-elementor-integration.zip) from the latest release.
2. Log in to the WordPress admin dashboard.
3. Navigate to **Plugins** > **Add New** > **Upload Plugin**.
4. Upload the `.zip` file, click **Install Now**, and then click **Activate**.

Use the `zoho-crm-elementor-integration.zip` file listed under the release's **Assets**, not the "Source code" archives or the green **Code** > **Download ZIP** button. The GitHub-generated archives include the version number in the folder name, which WordPress then treats as part of the plugin's directory.

---

## Configuration

### 1. Connect Zoho CRM

1. In WordPress, navigate to **Settings** > **Zoho CRM**. The **Connection** tab shows the **Homepage URL** and **Authorized Redirect URI** for this site.
2. Sign in to the [Zoho API Console](https://api-console.zoho.com/) with a Zoho CRM administrator account.
3. Click **Add Client** and select **Server-based Applications**.
4. Enter a client name (Zoho does not allow the word "Zoho" in it), then paste the **Homepage URL** and **Authorized Redirect URI** from WordPress. Click **Create**.
5. Copy the **Client ID** and **Client Secret** into the WordPress settings, select the **Zoho data center** and click **Save**.
6. Click **Connect to Zoho CRM**, sign in with the Zoho user the records should come from, and click **Accept**.

The connection status, organization and connected user are then shown on the **Connection** tab. Use **Test connection** to confirm that the connection still works, and **Reload Zoho fields** after adding fields, users or modules in Zoho (the field lists are cached for 12 hours).

#### Data centers

Select the data center that matches the address of the Zoho CRM account:

| Zoho CRM address | Data center |
| --- | --- |
| crm.zoho.com | United States |
| crm.zoho.eu | Europe |
| crm.zoho.uk | United Kingdom |
| crm.zoho.in | India |
| crm.zoho.com.au | Australia |
| crm.zoho.jp | Japan |
| crm.zohocloud.ca | Canada |
| crm.zoho.sa | Saudi Arabia |
| crm.zoho.com.cn | China |

#### Self Client alternative

When the site cannot receive Zoho's redirect, e.g., on a password-protected staging site, connect with a Self Client instead:

1. In the Zoho API Console, click **Add Client** and select **Self Client**.
2. Save the Client ID and Client Secret in WordPress as above.
3. In the Self Client, open **Generate Code**, enter the scopes shown under **Alternative: connect with a Self Client grant code** in WordPress, choose a duration of 10 minutes and click **Create**.
4. Paste the generated code into WordPress within 10 minutes and click **Connect with code**.

#### Scopes

The plugin requests `ZohoCRM.modules.ALL`, `ZohoCRM.settings.READ`, `ZohoCRM.users.READ` and `ZohoCRM.org.READ`. It reads module, field and user lists, and creates, updates and tags records. It never deletes records, except for test records created with `wp zoho-crm test --cleanup`.

### 2. Add the action to an Elementor form

1. Open a page in the Elementor editor and select the **Form** widget.
2. In the **Actions After Submit** section, add the **Zoho CRM** action.
3. Expand the new **Zoho CRM** section and configure the settings below.
4. Click **Update** or **Publish** to save the page.

A field's ID is shown in the Elementor editor under the field's **Advanced** tab, in the **ID** setting.

| Setting | Description |
| --- | --- |
| **Zoho module** | The module the record is created in, e.g., Leads or Contacts. |
| **Existing records** | **Update the existing record** (recommended) or **Always create a new record**. |
| **Duplicate check fields** | Optional. Comma-separated Zoho API names used to find an existing record. Leave blank to use the module's unique fields (Email for Leads and Contacts). |
| **Field mapping** | One row per Zoho field. Each row takes its value from a form field, a fixed value or a submission detail, with an optional **Value when empty** and an optional **Only for new records** switch (see below). |
| **Tags for every submission** | Comma-separated tags added to every record from this form. |
| **Conditional tags** | Rules of the form "if field *X* (equals, contains, ...) value *Y*, add tags *Z*". |
| **Send to Zoho** | **For every submission**, **Only when all conditions match** or **Only when any condition matches**. |
| **Record owner** | A Zoho user to own the record. Defaults to the connected Zoho user. |
| **Assignment rule ID** | Optional. Applies a Zoho assignment rule instead of a fixed owner. |
| **Run Zoho automation** | Workflow rules, approval processes and blueprints to run when the record is saved. Workflow rules are selected by default. |
| **Add a note to the record** | Adds a note with a title and content. `[all-fields]` lists every submitted field. `[field id="..."]` inserts one field. |
| **Attach uploaded files** | Comma-separated IDs of File Upload fields whose files are attached to the record. Set each upload field's **Attachment Type** to **Attach as link**, so the file is stored on the server long enough to be uploaded. |
| **Clear Zoho fields left blank** | Off by default: blank form fields are skipped, so existing Zoho data is never erased when a record is updated. |

### Keeping existing Zoho data

When **Existing records** is set to **Update the existing record**, every mapped field that has a value replaces what is already in Zoho. Blank form fields are skipped, so they never erase existing data. Two settings stop placeholder values from replacing real data:

* **Value when empty:** Sent only when the submission creates a new record. When the form field is blank and the visitor is already in Zoho, the field is left as it is.
* **Only for new records:** Turn this on for a mapping row (e.g., a fixed Company value of "School") to send that field only when a new record is created. A visitor who is already in Zoho keeps their existing value.

Before saving, the plugin searches Zoho for an existing record using the **Duplicate check fields**, or Email for Leads and Contacts. Other modules need **Duplicate check fields** set for these two settings to take effect. If the search fails, the fields are sent as they would be for a new record, and the activity log entry says so. The search is skipped when no mapping uses either setting, and when **Existing records** is **Always create a new record**.

Zoho's search can take a while to list a record that was just created, so the plugin also remembers each record it saves for 10 minutes and treats it as existing during that time. If the lead is deleted in Zoho within those 10 minutes, a new submission from the same person is treated as existing and Zoho may reject it for a missing required field. The failure appears in the activity log.

### Conditions and conditional tags

* The available conditions are **Equals**, **Does not equal**, **Contains**, **Does not contain**, **Is empty**, **Is not empty**, **Greater than (number)** and **Less than (number)**.
* Matching ignores letter case and surrounding spaces, so "teacher" matches "Teacher".
* For checkbox and multi-select fields, **Equals** matches when that option is one of the selected options. **Contains** matches when any selected option contains the text.
* A submission can match several rules and receive several tags. Duplicate tags are removed.

### Field types

Values are converted to the Zoho field's type before they are sent:

| Zoho field type | Conversion |
| --- | --- |
| Multi-select picklist | Each checked option, or each comma-separated value, becomes one picklist value. |
| Number, long integer | Digits only, e.g., "1,250" becomes 1250. |
| Decimal, currency, percent | The numeric part, e.g., "$1,250.50" becomes 1250.5. |
| Date | Any date WordPress can read, sent as YYYY-MM-DD. |
| Date/time | Sent in ISO 8601 format in the site's time zone. |
| Checkbox (boolean) | "0", "false", "no", "off" and blank are false. Any other value is true. |
| Lookup, user | The value is used as the record or user ID. |

Picklist values must match an existing option in Zoho exactly. Zoho may reject or add unknown options depending on the field's settings.

---

## Activity log and notifications

Navigate to **Settings** > **Zoho CRM** > **Activity log** to review submissions. Each entry shows the date, status, form, module, a link to the Zoho record and a summary. Select an entry's date to see the data sent and Zoho's response.

| Status | Meaning |
| --- | --- |
| **Sent** | The record was created or updated, with its tags, note and attachments. |
| **Warning** | The record was saved, but a tag, note or attachment was not. |
| **Failed** | Zoho did not accept the record. The visitor's submission still completed. |
| **Skipped** | The form's send conditions did not match, so nothing was sent. |

Failed entries include a **Resend to Zoho CRM** button, which sends the stored data again, e.g., after a required field is added to the mapping or the connection is restored.

The **Notifications and log** tab sets the alert email address, turns failure alerts on or off, sets how long log entries are kept (90 days by default), and controls whether the submitted data is stored for successful submissions. When storage is turned off, data is kept only for failed submissions so they can be resent.

---

## Migration from Forms Integrations

Sites that use the "Integrations of Zoho CRM with Elementor Form Pro" plugin by Forms Integrations can move to this plugin without reconnecting Zoho:

1. Install and activate this plugin. Leave the Forms Integrations plugin active.
2. Navigate to **Settings** > **Zoho CRM** and click **Import existing connection**, or run `wp zoho-crm import-connection`.
3. Preview the conversion:

   ```bash
   wp zoho-crm migrate --dry-run
   ```

   Each Elementor form with integrations is listed with its converted settings. The integrations of one form are combined into one Zoho CRM action, and their conditions become conditional tags and send conditions.
4. Apply the conversion and deactivate the Forms Integrations plugin, so submissions are not sent twice:

   ```bash
   wp zoho-crm migrate --deactivate-legacy --user=<admin-username>
   ```

5. Submit each form once and review the **Activity log**.

The migration sets **Existing records** to **Update the existing record**, so a repeat submission updates the visitor's record rather than creating a duplicate. Change it to **Always create a new record** on a form to keep the previous behavior.

---

## Behavior and limitations

* **Visitors are not affected by errors:** If Zoho rejects a submission, the form still submits successfully for the visitor. The error is logged, an alert is emailed, and the Zoho error message is shown only to logged-in users who can edit the page, e.g., administrators testing the form.
* **Required Zoho fields:** Zoho rejects a record that lacks a required field (e.g., Last Name for Leads and Contacts). Map every required field, and use **Value when empty** when the form field is optional.
* **Field list caching:** Modules, fields and users are cached for 12 hours. Click **Reload Zoho fields** on the **Connection** tab, or run `wp zoho-crm refresh`, to load changes immediately.
* **Token refresh:** Access tokens are refreshed automatically. If the refresh token is revoked in Zoho, the **Connection** tab shows the error and the site must be reconnected.
* **Data sent to Zoho:** Only the mapped fields, tags, note and selected attachments. The visitor's IP address and browser are sent only when mapped.
* **Encryption:** The client secret and refresh token are encrypted with keys derived from the site's `AUTH_KEY` and `SECURE_AUTH_KEY`. Changing those keys in `wp-config.php` requires reconnecting Zoho.
* **Uninstall:** Deactivating the plugin keeps its settings and log. Deleting (uninstalling) the plugin removes its options, cached metadata, scheduled cleanup task and activity log table. The Zoho connection can also be revoked with **Disconnect** on the **Connection** tab.

---

## WP-CLI support

```bash
wp zoho-crm status                       # Connection details and token check
wp zoho-crm refresh                      # Reload modules, fields and users
wp zoho-crm fields Contacts              # List a module's fields and API names
wp zoho-crm log --limit=20               # Recent activity log entries
wp zoho-crm import-connection            # Import the Forms Integrations connection
wp zoho-crm migrate --dry-run            # Preview the Forms Integrations migration
wp zoho-crm test --email=test@example.com --tags="Plugin Test" --note --cleanup
```

`wp zoho-crm test` sends a record as a form submission would, and `--cleanup` deletes it afterwards. Additional fields can be set with `--field="Company=Example,State=VA"`, a file attached with `--attach=/path/to/file.pdf`, and a new record forced with `--insert`.

### Forcing plugin updates via WP-CLI

To check GitHub for an update and install it immediately:

```bash
wp transient delete update_plugins && wp plugin update zoho-crm-elementor-integration
```

---

## Development

* The plugin uses the Zoho CRM v8 endpoints `settings/modules`, `settings/fields`, `users`, `org`, `{module}/upsert`, `{module}`, `{module}/{id}/actions/add_tags`, `{module}/{id}/Notes` and `{module}/{id}/Attachments`.
* The OAuth redirect is handled by `admin-post.php?action=zcei_oauth_callback`, which verifies the logged-in administrator's session, checks a single-use state value and accepts only Zoho accounts servers.
* Activity is stored in the `{prefix}zcei_log` table. Old entries are removed by the daily `zcei_daily_cleanup` cron event.
* The `plugin-update-checker/` directory is committed to the repository and must stay inside the plugin folder for automatic updates to work.
* Publishing a GitHub release runs the **Build plugin ZIP** workflow, which attaches `zoho-crm-elementor-integration.zip` to the release. Files listed in `.distignore` (including `docs/`) are left out of the ZIP. To release a new version, update the `Version` header in `zoho-crm-elementor-integration.php`, `ZCEI_VERSION` and this README, then publish a release tagged with the matching version (e.g., `v1.0.1`).

---

## License

Licensed under the GPL-3.0 License. See [LICENSE](LICENSE).
