<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
$isAdmin = current_user()['role'] === 'admin';
$page_title = 'How to use BrgyTrace'; $page_sub = 'Support'; $active = 'help';
include __DIR__ . '/includes/layout_top.php';
?>
<?php if ($isAdmin): ?>
<div class="help-guide">
  <section class="help-guide-section">
    <h2>Administrator process</h2>
    <p>Set up access, confirm barangay details, and keep the system protected.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">1</span>Review system status</h3>
        <p>Check recent sign-ins, locked accounts, resident totals, and system checks when you open the dashboard.</p>
        <a href="dashboard.php">Open the Dashboard &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="barangay-info">
        <h3><span class="help-step-number">2</span>Set up barangay information</h3>
        <p>In Settings, choose the barangay and municipality, check the province, and enter the Punong Barangay. You can also upload a left logo (municipality), a right logo (barangay) and a watermark seal. Use PNG, JPEG or WebP files up to 2 MB each; a preview shows before you save.</p>
    <p>Both logos print at the top of printed reports, and the right logo also prints on certificates. The watermark is saved but is not printed yet. If a Word template already has its own logos, the Word file is used for that part.</p>
        <a href="settings.php">Open Settings &rarr;</a>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">3</span>Manage staff accounts</h3>
        <p>Create or update Administrator and Secretary accounts. Secretaries handle certificate requests. Keep at least one Administrator account and use strong initial passwords.</p>
        <p>A locked account shows as Locked in the list. It unlocks by itself after the lock time, or you can edit the user and set a new password to unlock it now.</p>
        <a href="users.php">Manage Users &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="import-residents">
        <h3><span class="help-step-number">4</span>Import the residents list</h3>
        <ol>
          <li>In Settings, open Residents list (CSV) and choose Download CSV template.</li>
          <li>Fill it in Excel. Required columns: last_name, first_name, birthdate (YYYY-MM-DD, for example 1990-01-31), sex (Male or Female) and purok. An empty civil_status becomes Single.</li>
          <li>Save it as CSV UTF-8 (File &rarr; Save As &rarr; CSV UTF-8, Comma delimited), choose the file and press Import residents.</li>
        </ol>
        <p>New residents are added. People who are already listed (same name and birthdate) are skipped, or updated if you tick the update box. Rows with a problem are skipped and listed with the row number and the reason; fix them in Excel and import again. The file can be up to 5 MB. Imported residents show right away on the Secretary&rsquo;s Residents and Issue certificate screens.</p>
        <a href="settings.php#resident-import">Open Residents list (CSV) &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="security">
        <h3><span class="help-step-number">5</span>Security and sign-in</h3>
        <p>In Settings &rarr; Security choose how many minutes of inactivity sign a user out, how many wrong passwords lock an account, and how long the lock lasts. The sign-in page uses the saved values right away and shows the limit under the form.</p>
        <ul>
          <li>After a wrong password, the sign-in page shows how many attempts are left.</li>
          <li>A locked account shows the minutes left before it can try again.</li>
          <li>A username that does not exist shows &ldquo;Username not found&rdquo; and is not counted.</li>
          <li>A user who is inactive for the chosen time is signed out automatically, and the sign-in page says so.</li>
          <li>The eye icon in the password box shows or hides the password.</li>
        </ul>
        <a href="settings.php">Review Security settings &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="backup">
        <h3><span class="help-step-number">6</span>Back up and restore</h3>
        <p>In Settings &rarr; Backup choose the daily backup time, how many days of daily backups to keep, the folder on this computer (use Browse to pick or create one) and an optional second copy folder. A USB drive works, and so does a folder inside OneDrive or Google Drive, which gives you a cloud copy through the sync program.</p>
        <p>Each backup contains all records plus the logos and Word templates. One backup per month is also kept, the latest of that month. Daily backups older than the days you chose are deleted.</p>
        <p>A backup starts by itself the first time anyone signs in after the daily time, if today&rsquo;s is not done yet. To run it even when nobody signs in, create a Windows Task Scheduler task. Open Command Prompt and run this, replacing YOUR-FOLDER with the project folder name:</p>
        <p><code>schtasks /Create /TN "BrgyTrace Backup" /SC MINUTE /MO 30 /TR "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\YOUR-FOLDER\backup_cron.php\"" /F</code></p>
        <p>The computer and XAMPP&rsquo;s MySQL must be running at that time. The task only makes a backup when one is due.</p>
        <p>On the Backup and download page, Back up now makes a backup immediately, Download saves any backup as a .zip you can keep on a USB stick, and Restore brings an old backup back.</p>
        <p id="restore-backup"><strong>Before restoring a backup:</strong> restoring replaces the current data with the chosen backup and restores its logos and templates. Anything entered after that backup is lost. You must type RESTORE and confirm. A safety copy of the current data is saved first. Test a restore on a separate computer from time to time.</p>
        <a href="backup.php">Open Backup and download &rarr;</a>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">7</span>Upload certificate templates</h3>
        <p>In Settings, open Certificate templates, enter a name, choose the matching certificate type, and upload a Word .docx file. You can upload as many templates as needed; each file can be up to 10 MB.</p>
        <p>Put supported placeholders in the document, such as <code>{{resident_name}}</code>, <code>{{purpose}}</code>, <code>{{issue_date}}</code>, <code>{{reference_number}}</code>, and <code>{{barangay_name}}</code>. Keep each placeholder together in one piece of text. Paragraphs, tables, basic text formatting, page breaks, and inline PNG/JPEG/GIF images are supported; advanced Word layouts may look different.</p>
        <p>A template used by a certificate cannot be removed.</p>
        <a href="settings.php#certificate-templates">Manage Certificate templates &rarr;</a>
      </article>
    </div>
  </section>

  <section class="help-guide-section">
    <h2>Records and oversight</h2>
    <p>Keep resident information accurate and review important system activity.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card">
        <h3>Maintain resident records</h3>
        <ol>
          <li>Open Residents and search before adding a new record.</li>
          <li>If the resident is not listed, add the record and enter the required details. To add many residents at once, import the list (step 4 above).</li>
          <li>Review the information for accuracy before saving.</li>
        </ol>
        <a href="residents.php">Open Residents &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="reports">
        <h3>Read and print reports</h3>
        <ol>
          <li>Open Reports and choose a month, or press Use a date range for exact dates (up to 1 year).</li>
          <li>Review the certificates issued per day and by type, the fees by receipt type, and the pending cases for that period.</li>
        <li>Press Print report for a printed copy with the barangay header and both logos, page numbers, a detailed list of the certificates (no resident names) and signature lines. Set the Punong Barangay name in Settings first.</li>
        </ol>
        <p>Only certificates that were issued and confirmed as printed are counted.</p>
        <a href="reports.php">Open Reports &rarr;</a>
      </article>
      <article class="card-box help-step-card">
        <h3>Review the audit log</h3>
        <p>Review sign-ins and system changes, including backups, downloads and restores. Open <b>View details</b> on an entry to see its recorded details. Certificate requests and printing are handled from a Secretary account.</p>
        <a href="audit.php">Open Audit log &rarr;</a>
      </article>
    </div>
  </section>
</div>
<?php else: ?>
<div class="help-guide">
  <section class="help-guide-section">
    <h2>Issue a certificate</h2>
    <p>From request to print.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">1</span>Request, blotter check and fee</h3>
        <p>Search for the resident and select the matching record. If the resident is not listed, add the resident and return to the request. Choose the certificate type and enter the purpose. BrgyTrace checks every party of every open case. If a party written by name only looks like the resident, answer <b>Same person</b> or <b>Not the same person</b>. The fee is suggested from the fee table; to waive it, tick Waive and choose a reason such as first-time jobseeker (RA 11261). Every waiver is written to the audit log.</p>
        <a href="issue.php">Start a certificate request &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="receipt">
        <h3><span class="help-step-number">2</span>Record the receipt</h3>
        <p>The resident pays the treasurer first. Record the OR number and amount, or the cash-ticket booklet series with the first and last ticket number, and the date paid. A resident with a pending case always gets an OR. An OR number can be recorded only once, and a ticket range may not overlap an earlier range of the same series (a new booklet that starts again at 1 is fine). If one OR pays for several certificates of the same resident, choose &ldquo;The same OR also covers this certificate&rdquo;. Free and waived certificates skip this step. When the receipt is saved, the certificate gets its control number. The treasurer then confirms or flags the receipt.</p>
      </article>
      <article class="card-box help-step-card">
        <h3><span class="help-step-number">3</span>Template, signer and edits</h3>
        <p>BrgyTrace loads the default active template for the certificate type and fills in the details from the records. The shaded fields (name, address, purpose, date, fee, receipt, signer and control number) are locked. Choose the signing official and edit only the other wording. If the type has no active template, ask the Administrator to add one in Settings; printing is blocked until then.</p>
      </article>
      <article class="card-box help-step-card" id="print-confirm">
        <h3><span class="help-step-number">4</span>Print and confirm</h3>
        <p>Review the preview and press Print. BrgyTrace first checks that no locked field was changed. Choose the printer and number of copies in the browser print dialog; the page is A4, portrait.</p>
        <p>When the dialog closes, BrgyTrace asks: <b>Did the certificate print successfully?</b></p>
        <ul>
          <li><b>Yes, it printed</b>: the certificate is saved as Issued with the print date and time. The generated text and your edited text are both saved, and the difference is written to the audit log.</li>
          <li><b>No, it did not print</b>: nothing is saved as printed. Press Print again when you are ready.</li>
        </ul>
        <p>The system cannot see the printer, so answer honestly. Check the printed certificate before handing it to the resident. To print an issued certificate again, open it from Certificates and press Reprint: you must give a reason, and the copy is marked &ldquo;REPRINT&rdquo; with the same control number.</p>
      </article>
    </div>
  </section>

  <section class="help-guide-section">
    <h2>Records</h2>
    <p>Keep resident and incident records complete and accurate.</p>
    <div class="help-guide-grid">
      <article class="card-box help-step-card">
        <h3>Record a blotter case</h3>
        <ol>
          <li>Open Blotter and choose a new entry.</li>
          <li>Add every complainant and respondent. Choose the resident record when there is one, or type the name as written.</li>
          <li>Enter the incident date, the stage and the summary.</li>
          <li>Review the information and save the record.</li>
        </ol>
        <a href="blotter_add.php">Add a blotter entry &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="blotter-status">
        <h3>Update or find a blotter case</h3>
        <ol>
          <li>Open Blotter and click the case number.</li>
          <li>Choose the Katarungang Pambarangay stage (Filed, Under Mediation, Under Conciliation, Under Arbitration, Settled, Dismissed or Certificate to File Action issued) and press Save. The first four count as pending.</li>
          <li>Add a party, or link a party written by name to the resident record.</li>
          <li>Print the Pending-Case List every week for use when the computer is down.</li>
        </ol>
        <p>A party of a pending case pays the pending-case rate in the fee table and needs an OR. Once the case is settled, dismissed or closed, new requests use the regular fee. A request that was already started keeps its original fee.</p>
        <a href="blotter.php">Open Blotter &rarr;</a>
      </article>
      <article class="card-box help-step-card">
        <h3>Find or add a resident</h3>
        <ol>
          <li>Open Residents and search before adding a new record. Residents imported by the Administrator are listed here.</li>
          <li>If the resident is not listed, choose Add resident and enter the required details.</li>
          <li>Review the information for accuracy before saving.</li>
        </ol>
        <a href="residents.php">Open Residents &rarr;</a>
      </article>
      <article class="card-box help-step-card" id="reports">
        <h3>Read and print reports</h3>
        <ol>
          <li>Open Reports and choose the date range.</li>
          <li>Review the certificates issued per day and by type, the fees by receipt type, and the pending cases for that period.</li>
          <li>Press Print report for a printed copy with the barangay header and logo.</li>
        </ol>
        <p>Only certificates that were issued and confirmed as printed are counted.</p>
        <a href="reports.php">Open Reports &rarr;</a>
      </article>
    </div>
  </section>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>