<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/certificate_templates.php';
require_once __DIR__ . '/includes/residents_import.php';
require_login();
$role = current_user()['role'];
$page_title = 'How to use BrgyTrace'; $page_sub = 'Support'; $active = 'help';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="help-guide">
<?php if ($role === 'admin'): ?>
  <nav class="card-box help-toc">
    <strong>On this page:</strong>
    <a href="#admin-steps">Setting up</a> · <a href="#settings-guide">Settings, section by section</a> · <a href="#accounts">User accounts</a> · <a href="#oversight">Reports and audit log</a>
  </nav>

  <section class="help-guide-section" id="admin-steps">
    <h2>Setting up BrgyTrace</h2>
    <p>Do these once, in this order, before the secretary starts issuing certificates.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">1</span>Barangay information and officers</h3>
        <p>Enter the Punong Barangay, secretary, treasurer and other signing officials, and upload the logos. <a href="#set-barangay">Details</a></p>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">2</span>Fee table</h3>
        <p>Copy the fees from the barangay&rsquo;s revenue ordinance. <a href="#set-fees">Details</a></p>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">3</span>Certificate templates</h3>
        <p>Upload one Word template for every certificate type that is issued. <a href="#set-templates">Details</a></p>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">4</span>Residents list</h3>
        <p>Import the barangay&rsquo;s resident list so the secretary does not type it. <a href="#set-residents">Details</a></p>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">5</span>Backup and backup key</h3>
        <p>Choose the backup time and folders and create the backup key; the private key goes to the Punong Barangay&rsquo;s USB drive. <a href="#set-backup">Details</a></p>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">6</span>User accounts</h3>
        <p>Create one account for each person and change the sample passwords. <a href="#accounts">Details</a></p>
      </article>
    </div>
  </section>

  <section class="help-guide-section" id="settings-guide">
    <h2>Settings, section by section</h2>
    <p>Each section in Settings has a <span class="help-link" aria-hidden="true">?</span> button that opens its part below.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card" id="set-barangay">
        <h3>Barangay information</h3>
        <ul>
          <li><b>Province, municipality and barangay</b> print in the header of reports and certificates. Choose the municipality first; the barangay list is available for Sulop.</li>
          <li><b>Punong Barangay</b> is required. The name prints under &ldquo;Noted by&rdquo; on every report.</li>
          <li><b>Secretary and treasurer</b> fill the <code>{{barangay_secretary}}</code> and <code>{{barangay_treasurer}}</code> placeholders.</li>
          <li><b>Other officials who may sign</b>: press <b>+ Add an official</b> and type the name and position, for example Juan Dela Cruz, Barangay Kagawad. Press &times; to remove one. When printing, the secretary chooses the Punong Barangay or one of these. The secretary and the treasurer cannot be added: they do not sign certificates.</li>
          <li><b>Logos</b>: the left logo (municipality) and right logo (barangay) print at the top of reports; the right logo also prints on certificates. PNG, JPEG or WebP, up to 2 MB each. A preview shows before you save. If a Word template has its own logos, the template is used.</li>
        </ul>
      </article>
      <article class="card-box help-step-card" id="set-fees">
        <h3>Fees and receipts</h3>
        <ul>
          <li>Copy each fee from the barangay&rsquo;s revenue ordinance and type the ordinance number.</li>
          <li><b>Offered</b>: only certificates switched on appear in the lists: Issue certificate, the type filter in Certificates and Reports, and the template upload. A type switched off that already has certificates stays in the filters under <li><b>Offered</b>: only certificates switched on can be requested.</li>ldquo;No longer offered<li><b>Offered</b>: only certificates switched on can be requested.</li>rdquo;, so its old records can still be found.</li>
          <li><b>Fee with a pending case</b>: charged when the resident is a party in a pending blotter case. It cannot be lower than the regular fee.</li>
          <li><b>Fee with a pending case</b>: applies when the secretary confirms that the requester is a party, complainant or respondent, of an open case. Such a resident pays with an OR, and a conduct certificate is flagged for the signing official.</li>
          <li><b>About good conduct</b>: for these certificates (such as a clearance), a pending case is flagged so the signing official decides whether to sign.</li>
          <li>The secretary sees the suggested fee and can waive it only by choosing a reason. Every waiver is written to the audit log.</li>
          <li><b>Control-number prefix</b>: certificates are numbered PREFIX-YEAR-000001, -000002, and so on; the example under the box changes as you type.</li>
          <li><b>Price of one cash ticket</b>: the secretary then sees how many tickets a certificate needs.</li>
          <li><b>+ Add certificate type</b>: for a certificate that is not in the list, type its name, the regular fee and the fee with a pending case (leave it blank if it is the same), then save. It appears at once in the secretary&rsquo;s certificate list and in the template upload list; upload a Word template for it before it is printed. A type you added can be removed with <b>Remove</b> only while no certificate or template uses it; after that, switch off <b>Offered</b> instead. Built-in types can only be switched off. Names must be different from existing ones, ignoring capital letters and spaces.</li>
          <li>Before saving, a popup lists the old and new values. New requests use the new fees; requests already started keep their fee.</li>
        </ul>
      </article>
      <article class="card-box help-step-card" id="set-templates">
        <h3>Certificate templates</h3>
        <ol>
          <li>Make the certificate in Word and type placeholders where the details go.</li>
          <li>In Settings, enter a name, choose the certificate type and upload the .docx file (up to 10 MB).</li>
          <li>The first template of a type becomes its <b>default</b>. Use <b>Make default</b> to change it, and <b>Deactivate</b> to stop using one.</li>
        </ol>
        <p>A type with no active template cannot be printed. A template that was used by a certificate cannot be removed. Keep each placeholder in one piece of text, with the same formatting from <code>{{</code> to <code>}}</code>. Paragraphs, tables, basic formatting, page breaks and pictures are supported; complex Word layouts may look different, so check the preview.</p>
        <details class="help-placeholders">
          <summary>All placeholders</summary>
          <table class="table table-sm mt-2 mb-0">
            <?php foreach (certificate_template_placeholders() as $key => $label): ?>
              <tr><td><code>{{<?= e($key) ?>}}</code></td><td><?= e($label) ?></td></tr>
            <?php endforeach; ?>
          </table>
        </details>
      </article>
      <article class="card-box help-step-card" id="set-residents">
        <h3>Residents list</h3>
        <p><b>Where does the resident list come from?</b> Choose <em>Own list</em> if the barangay keeps its residents in Excel or an RBI and has no BIMS: there are no BIMS reminders, and residents imported from a file are labelled &ldquo;Excel import&rdquo;. Choose <em>BIMS</em> if the barangay uses the Barangay Inhabitants Monitoring System: the secretary is reminded to upload the resident template again (every 180 days unless you change it) and to export the residents first registered in BrgyTrace for BIMS.</p>
        <ol>
          <li>Press <b>Download a blank template</b>, or use the barangay&rsquo;s own Excel list.</li>
          <li>Columns: <?= e(implode(', ', residents_import_columns())) ?>. Required: last_name, first_name, birthdate, sex, civil_status and purok. Birthdate as mm/dd/yyyy, for example 01/31/1990 (older files in yyyy-mm-dd still work).</li>
          <li>In Excel: File &rarr; Save As &rarr; <b>CSV UTF-8 (Comma delimited)</b>. The secretary opens <b>Residents &rarr; Resident list file</b>, chooses the file and presses <b>Upload and preview</b> (up to 2 MB). The admin can also upload it in <b>Settings &rarr; Resident list</b>.</li>
          <li>Every row is shown first, and nothing is saved yet: <b>Error</b> (missing field, bad date, bad sex or civil status; skipped), <b>Same person</b> (same last name, first name and birthdate: empty fields are filled, and the secretary chooses for fields that differ), <b>Possible match</b> (same birthdate and a similar name: the secretary chooses Merge or Keep both) and <b>New</b>.</li>
          <li>Press <b>Confirm and save</b>. Rows with errors are skipped; fix them in Excel and upload again. Cancel deletes the uploaded file.</li>
        </ol>
      </article>
      <article class="card-box help-step-card" id="set-backup">
        <h3>Backup and restore</h3>
        <ul>
          <li><b>Daily backup time</b>: choose a time when the computer is on. A backup also starts when someone signs in after that time, if today&rsquo;s is not done yet.</li>
          <li><b>Keep daily backups</b>: older daily backups are deleted; the last backup of each month is always kept.</li>
          <li><b>Saved on this computer</b>: press Browse to choose or create a folder. Backups already made stay in the old folder.</li>
          <li><b>Second copy folder</b>: a USB drive kept by the custodian. Copies there are the same sealed files.</li>
          <li><b>Backup key</b> (once, at setup): type a passphrase of at least 12 characters twice and press <b>Create the key and download the private key</b>. BrgyTrace makes an RSA-3072 key pair. The public key stays on this computer and only locks backups; the private key file downloads once, locked with the passphrase. Save it on the Punong Barangay&rsquo;s USB drive and write the passphrase on paper, kept apart from the drive. Neither is kept on this computer or in the database. Without them, a backup cannot be restored.</li>
        </ul>
        <p>Each backup is one sealed file (.backup.enc) that holds all records, the logos and the Word templates, sealed with the public key (AES-256). On the Backup page, <b>Back up now</b> makes one at once and <b>Download</b> saves the sealed file.</p>
        <p id="restore-backup"><b>Restoring</b> replaces all current data with the chosen backup; anything recorded after it is lost. Choose the backup from the list or upload a .backup.enc file, choose the private key file from the Punong Barangay&rsquo;s USB drive, type its passphrase and RESTORE, then confirm in the popup. The key is used only for that restore and is not kept. A sealed safety copy of the current data is saved first. Test a restore on another computer from time to time.</p>
        <p>To back up even when nobody signs in, create a Windows Task Scheduler task (replace YOUR-FOLDER with the project folder):</p>
        <p><code>schtasks /Create /TN "BrgyTrace Backup" /SC MINUTE /MO 30 /TR "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\YOUR-FOLDER\backup_cron.php\"" /F</code></p>
      </article>
      <article class="card-box help-step-card" id="set-security">
        <h3>Security</h3>
        <ul>
          <li><b>Sign out after inactivity</b>: a user who does nothing for this many minutes is signed out.</li>
          <li><b>Failed sign-in attempts</b> and <b>lock duration</b>: after that many wrong passwords within the lock window, the account is locked for that many minutes. A correct sign-in clears the count.</li>
          <li>The sign-in page shows how many tries are left and how long a lock lasts.</li>
        </ul>
      </article>
      <article class="card-box help-step-card" id="set-retention">
        <h3>Blotter retention</h3>
        <p>By default every case is kept, with no time limit (0 years), as the barangay keeps its settled and dismissed cases. If the barangay adopts a records disposition schedule, enter its number of years. Tick <b>Also remove</b> to delete older closed cases now; a popup shows how many will be removed. Pending cases are never removed. Every removal is written to the audit log and can be undone only by restoring a backup.</p>
      </article>
      <article class="card-box help-step-card" id="set-receipts">
        <h3>Receipt rules</h3>
        <p>The cash-ticket price is set under Fees and receipts. Each OR number and ticket can be recorded only once, and a resident with a pending blotter case always pays with an OR.</p>
      </article>
    </div>
  </section>

  <section class="help-guide-section" id="accounts">
    <h2>User accounts</h2>
    <div class="help-guide-grid">
      <article class="card-box help-step-card">
        <h3>Roles</h3>
        <ul>
          <li><b>Secretary</b>, the main user: residents, blotter, receipts and certificates.</li>
          <li><b>Treasurer</b>: confirms or flags each receipt the secretary records. Cannot change records.</li>
          <li><b>Administrator</b>: settings, templates, accounts, audit log and backups.</li>
        </ul>
        <p>Give each person their own account under their real name, so the audit log shows who did what. Do not give one person both the secretary and treasurer roles. Keep two administrator accounts so you are never locked out.</p>
      </article>
      <article class="card-box help-step-card">
        <h3>Add, edit, disable</h3>
        <ul>
          <li><b>+ Add user</b> opens the form below the list. Passwords need at least 8 characters with letters and numbers.</li>
          <li><b>Edit</b> changes the name, role or password. A role change takes effect on the user&rsquo;s next click.</li>
          <li><b>Unlock</b> appears on a locked account.</li>
          <li><b>Disable</b> stops a person from signing in, for example when they leave office. Accounts are never deleted, because certificates, receipts and the audit log point to them. You cannot disable your own account or the last active administrator.</li>
        </ul>
        <a href="users.php">Open Users &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="devices">
        <h3>Other computers and sessions</h3>
        <ul>
          <li>Other barangay computers open BrgyTrace at the address shown in <b>Settings &rarr; Sign-in security</b> (https://&hellip;). Phones are not supported.</li>
          <li>A new computer first shows &ldquo;This device is not approved&rdquo; and a device code. On <b>Devices</b>, approve the device with the same code and give it a name. <b>Revoke</b> signs out anyone using it and stops it at once.</li>
          <li>Each account can be signed in on one device at a time. Another device is refused until that person signs out, closes the page (freed within about 3 minutes) or is idle past the sign-out time. On <b>Users</b>, <b>End session</b> frees an account that was left open.</li>
        </ul>
        <a href="devices.php">Open Devices &rarr;</a>
      </article>
    </div>
  </section>

  <section class="help-guide-section" id="oversight">
    <h2>Reports and audit log</h2>
    <div class="help-guide-grid">
      <article class="card-box help-step-card" id="reports">
        <h3>Reports</h3>
        <p>Choose a month or a date range (up to 1 year) to see certificates issued per day and by type, fees by receipt type, and pending cases. Print report gives a copy with the header, logos and signature lines. Only certificates confirmed as printed are counted.</p>
        <a href="reports.php">Open Reports &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="audit">
        <h3>Audit log</h3>
        <p>Every sign-in and change is recorded. Each entry is linked to the one before it, so a change made outside BrgyTrace breaks the chain. The Audit log page checks the chain every time it opens and shows whether it is intact. You can also compare it with the latest hash written to <code>backup-log.txt</code> with each backup.</p>
        <p><strong>Reading the list.</strong> The list shows 50 entries per page, newest first; use <em>Newer</em> and <em>Older</em> to move between pages. The colour of each action tells you what kind it is: <span class="audit-tag audit-tag-danger">red</span> is a possible problem (failed sign-in, duplicate receipt, refused change, flagged receipt, restored backup, disabled account), <span class="audit-tag audit-tag-warn">amber</span> is a change to settings, fees, users or a certificate, and <span class="audit-tag audit-tag-muted">grey</span> is a sign-in or sign-out. Long details are cut to two lines; press <em>Show all</em> to read the rest. To compare with the paper backup log, open <em>Check a hash from the paper log</em>.</p>
        <p><strong>Printing.</strong> <em>Print log</em>, beside the page title, prints the verification (chain status, latest hash and the hashes written in the backup log) on top, then every entry that matches the filter, oldest first, with the details written out. The screen shows 50 entries at a time, but Print log prints all of them. With no filter, it prints the current month; choose a month in the filter to print another one. Each printout is recorded in the log as &ldquo;Audit log printed&rdquo;.</p>
        <a href="audit.php">Open Audit log &rarr;</a>
      </article>
    </div>
  </section>

<?php elseif ($role === 'treasurer'): ?>
  <section class="help-guide-section">
    <h2>Treasurer</h2>
    <p>Your account checks that each receipt the secretary records for a certificate matches your OR stub or your count of cash tickets. You cannot change the secretary&rsquo;s records. Your RCD, RAAF, stock of accountable forms and bank deposits are not kept in BrgyTrace: they cover all the barangay&rsquo;s collections, not only certificates.</p>
    <p>After you sign in, the <strong>Dashboard</strong> shows what was collected today and this month, how many receipts are waiting for you, the receipts you flagged that are not yet fixed, and the latest receipts the secretary recorded. A yellow note appears when a receipt paid more than 3 days ago is still not confirmed.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card" id="confirm-receipts">
        <h3><span class="help-step-number">1</span>Confirm or flag receipts</h3>
        <ol>
          <li>Open <b>Receipts to confirm</b>. The boxes at the top show how many receipts are waiting, flagged and confirmed; click one to filter the list.</li>
          <li>Compare each row with your OR stub, or with your count of cash tickets: OR number or pieces, amount, date and payor.</li>
          <li>If it matches, press <b>Confirm</b>.</li>
          <li>If not, press <b>Flag</b>, write what is wrong (for example &ldquo;stub shows 2026 26513&rdquo;) and press <b>Save flag</b>. The secretary sees it on her dashboard.</li>
        </ol>
        <p>You can flag a confirmed receipt later if you find a mistake, or confirm a flagged one once it is fixed. Every decision is written to the audit log.</p>
        <a href="treasurer.php">Open Receipts to confirm &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="receipt-list">
        <h3><span class="help-step-number">2</span>Certificate receipts of the month</h3>
        <ol>
          <li>Open <b>Receipts of the month</b> and choose the month.</li>
          <li>The list shows every OR and cash ticket recorded for a certificate, with the total. Confirm the receipts still waiting first.</li>
          <li>Press <b>Print list</b> and check it against the certificate fees in your own RCD.</li>
        </ol>
        <p>Cash tickets are counted by piece (one stub has 200 pieces). Collections other than certificate fees are not in BrgyTrace.</p>
        <a href="treasurer.php?view=report">Open Receipts of the month &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="ticket-stub">
        <h3><span class="help-step-number">3</span>Stub of cash tickets in use</h3>
        <p>Cash tickets have no printed number. Write the stub number on each stub's cover and tear tickets in order; the piece number counts tickets from the start of the stub.</p>
        <ol>
          <li>On <b>Receipts to confirm</b>, under <b>Cash-ticket stub in use</b>, type the stub number and its first unused piece, then press <b>Save stub</b>.</li>
          <li>Do this when you start a new stub, or when tickets were used for fees other than certificates.</li>
        </ol>
        <p>The secretary&rsquo;s next cash-ticket receipt starts there. Only you can change it; the admin can only view it. Every change is written to the audit log.</p>
      </article>
    </div>
  </section>

<?php else: ?>
  <section class="help-guide-section">
    <h2>Issue a certificate</h2>
    <p>From request to print.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card" id="issue">
        <h3><span class="help-step-number">1</span>Request, blotter check and fee</h3>
        <p>Search for the resident and select the record; add the resident first if not listed. Choose the certificate type and enter the purpose. BrgyTrace checks every party of every open case. If a party written by name only looks like the resident, answer <b>Same person</b> or <b>Not the same person</b>. The answer counts for this request only; every later request asks again. Only a party linked to the resident record on the case page is found directly. The fee comes from the fee table; to waive it, tick Waive and choose a reason such as first-time jobseeker (RA 11261). Every waiver is written to the audit log.</p>
        <a href="issue.php">Start a certificate request &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="receipt">
        <h3><span class="help-step-number">2</span>Record the receipt</h3>
        <p>The resident pays the treasurer first; BrgyTrace does not issue receipts. Each certificate has its own OR or cash tickets. Copy the OR number (for example 2026 26512), or choose Cash tickets, and the date paid. Before saving, a popup shows what you typed; compare it with the receipt.</p>
        <ul>
          <li>A resident with a pending case always gets an OR.</li>
          <li>An OR number can be recorded only once.</li>
          <li>Cash tickets have no printed numbers. The treasurer sets the stub in use. BrgyTrace suggests the piece after the last one recorded in that stub and counts the last piece for you: a ₱100 certificate needs 10 pieces. Check the tickets the resident is holding; tickets may have been used for other fees, so change the stub or first piece if needed. Gaps are allowed, but a piece can be recorded only once.</li>
          <li>If the pieces pass piece 200, the rest continue at piece 1 of the next stub (for example stub 1 pieces 196&ndash;200 and stub 2 pieces 1&ndash;5). If the stub is used up and the treasurer has not set a new one, BrgyTrace asks you for the new stub number.</li>
          <li>Free and waived certificates skip this step.</li>
        </ul>
        <p>After saving, the certificate gets its control number and the treasurer confirms or flags the receipt. Flagged receipts show on your dashboard.</p>
      </article>
      <article class="card-box help-step-card" id="template">
        <h3><span class="help-step-number">3</span>Template, signer and edits</h3>
        <p>BrgyTrace loads the default template for the type and fills in the details. The shaded fields (name, address, purpose, date, fee, receipt, signer and control number) are locked. Choose the signing official and edit only the other wording. If the type has no active template, ask the administrator to add one.</p>
      </article>
      <article class="card-box help-step-card" id="print-confirm">
        <h3><span class="help-step-number">4</span>Print and confirm</h3>
        <p>Press Print. BrgyTrace checks that no locked field was changed and asks you to check the details once more. Choose the printer in the print dialog (A4, portrait). Afterwards BrgyTrace asks <b>Did the certificate print successfully?</b></p>
        <ul>
          <li><b>Yes</b>: the certificate is saved as Issued and can no longer be edited. Your edits are compared with the generated text in the audit log.</li>
          <li><b>No</b>: nothing is saved as printed. Press Print again.</li>
        </ul>
        <p>To print an issued certificate again, open it from Certificates and press Reprint. Give the reason in the popup; the copy is marked &ldquo;REPRINT&rdquo; with the same control number.</p>
      </article>
      <article class="card-box help-step-card" id="dash-flagged">
        <h3><span class="help-step-number">5</span>Receipts flagged by the treasurer</h3>
        <p>The dashboard lists the receipts the treasurer flagged, with the treasurer&rsquo;s note. Check each receipt against the OR or cash-ticket stub, then talk to the treasurer. When the receipt is corrected, the treasurer opens it and presses Confirm.</p>
      </article>
    </div>
  </section>

  <section class="help-guide-section">
    <h2>Records</h2>
    <div class="help-guide-grid">
      <article class="card-box help-step-card">
        <h3>Record a blotter case</h3>
        <ol>
          <li>Open Blotter and choose a new entry.</li>
          <li>Add every complainant and respondent. Choose the resident record when there is one, or type the name as written.</li>
          <li>Enter the incident date, the stage and the summary, then save.</li>
        </ol>
        <a href="blotter_add.php">Add a blotter entry &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="blotter-status">
        <h3>Update a blotter case</h3>
        <ol>
          <li>Open Blotter and click the case number.</li>
          <li>Choose the Katarungang Pambarangay stage and press Save. Filed, Under Mediation, Under Conciliation and Under Arbitration count as pending.</li>
          <li>Add a party, or link a party written by name to the resident record.</li>
          <li>If a respondent did not attend a summons, enter the summons date under <b>Did not attend a summons?</b> and press <b>Mark</b>. While the case is pending, the Punong Barangay decides on that person's certificate. Press <b>Clear</b> to undo a mistake.</li>
          <li>Press <b>Print pending cases</b> (top right) every week, so the list is on paper when the computer is down.</li>
        </ol>
        <p>A party of a pending case pays the pending-case fee and needs an OR: only respondents, or complainants too, as the administrator set in Settings. A request already started keeps its fee.</p>
        <a href="blotter.php">Open Blotter &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="residents">
        <h3>Residents and the resident list file</h3>
        <?php if (resident_uses_bims($pdo)): ?>
        <p class="small">BIMS is the Barangay Inhabitants Monitoring System the barangay uses for its resident list. BIMS has no export of its resident list, so BrgyTrace uses its own resident template. BrgyTrace reminds you to upload the updated template (new and changed residents from RBI Form B) every <?= bims_sync_days($pdo) ?> days.</p>
        <ol>
          <li>Search before adding a resident, to avoid duplicates.</li>
          <li>On Residents, press <b>BIMS resident list</b>. That page lets you upload the updated resident template, review the differences it finds, and export the residents first registered in BrgyTrace for encoding in BIMS.</li>
        </ol>
        <?php else: ?>
        <p class="small">The barangay keeps its own resident list in BrgyTrace (no BIMS).</p>
        <ol>
          <li>Search before adding a resident, to avoid duplicates.</li>
          <li>On Residents, press <b>Import or download list</b> to import an updated Excel list, review the residents it may have doubled, or download the whole list.</li>
        </ol>
        <?php endif; ?>
        <a href="residents.php">Open Residents &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="reports">
        <h3>Reports</h3>
        <p>Open Reports and choose the dates to see certificates issued per day and by type, fees by receipt type and pending cases. Print report gives a copy with the barangay header. Only certificates confirmed as printed are counted.</p>
        <a href="reports.php">Open Reports &rarr;</a>
      </article>
    </div>
  </section>
<?php endif; ?>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
