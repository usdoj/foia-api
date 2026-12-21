# FOIA Raw Data to Report

Adds a **Generate XML Report** submit button to full/default displays of
`raw_data_to_report` nodes.  Access requires node view and update access,
plus either the agency_manager role with a matching nonempty agency or
the bypass node access permission.

The button calls `GenerateXmlReportForm::generateXmlReport()`.

Note tests in RawDataToReport.feature.

## XML download tab

The **XML** tab at `/node/{node}/xml_download` serves the currently attached
XML file without regenerating it. It is available to authenticated users with
node, XML field, and file access, once an XML attachment exists. The response
uses `text/xml; charset=UTF-8` and an attachment disposition with the generated
filename. Downloads are private and are not stored in caches.

## Queue processing

The button adds `['nid' => (int) $node->id()]` to the
`raw_data_to_report_processing` queue, titled **Raw Data to Report Processing**.
The web request only queues the work. No CSV data is read into the queue item.

Run from the project root on the server:

```bash
drush queue:run raw_data_to_report_processing
```

The worker deliberately has no `cron` annotation setting. Drupal's automatic
cron and `drush cron` will not process it. Schedule the explicit `queue:run`
command using server cron; this module does not install a server schedule.
For example, a bounded invocation for that schedule is:

```bash
drush queue:run raw_data_to_report_processing --items-limit=1 --lease-time=3600
```

Use a lease longer than the maximum processing duration and avoid overlapping
runners. Revisit the lease and server PHP resource limits when CSV conversion
is implemented; a lease is not a processing timeout.

`RawDataToReportProcessing::generateXmlReport()` uses `XmlReportBuilder` to
create a **partial annual report XML document** and attaches it to `field_request_data_xml`.
The document uses the example's `iepd:FoiaAnnualReport` root and namespaces,
with `nc:DocumentApplicationName` set to `FOIA Annual Report Workbook`
(application version `1.1`), `nc:DocumentCreationDate/nc:Date` set to the current
generation date (`YYYY-MM-DD`, Drupal runtime timezone), and
`nc:DocumentDescriptionText` set to `FOIA Annual Report`. It is well-formed XML,
but is not yet a complete, schema-valid annual report. Additional CSV-derived sections
will be added to this module's builder; `foia_export_xml` is not modified.
The `nc:Organization` section uses the linked Agency taxonomy term's name and
`field_agency_abbreviation`, with `s:id="ORG0"`. Its `nc:OrganizationSubUnit`
children use the components from the uploaded paragraphs, in paragraph order,
with IDs `ORG1`, `ORG2`, etc. Component abbreviations come from
`field_agency_comp_abbreviation` on each component. Names and abbreviations are
escaped as XML text. The report node's own abbreviation is not used.
The Organization section is followed by `foia:DocumentFiscalYearDate`, using
the report node's `field_foia_annual_report_yr`, also used for CSV validation.

Each queue run compares attached CSV components with all `agency_component`
nodes linked to the Agency (including unpublished components). It appends
`Warning: no CSV has been attached for these Components: ` followed by missing
component names. This warning does not block generation; existing validation
errors still do. Components with an attached but invalid CSV receive validation
errors rather than a missing-upload warning. Missing components are not added
as XML subunits. Previous warnings are cleared with other processing messages.

It uses the field's configured directory and storage
scheme, with a unique filename, and replaces the current field reference.
Each filename includes the generation timestamp in `YYYY-MM-DD-HH-MM-SS`
format using the Drupal runtime timezone (normally the site default). Drupal
adds a numeric suffix if that filename already exists.
After the replacement is attached and the node saves successfully, the previous
XML file entity and its physical file are deleted. Previous revisions referencing
that file will no longer have that download available. Drupal file field hooks
manage file permanence and usage on node save.

Each click creates a separate job. The worker reads the latest node state when
processing; it does not snapshot the CSV selection. Deleted nodes are skipped.
Processing exceptions leave the item available for retry after its lease expires.
All CSVs are validated before aggregation and XML generation. Statute usage,
processed request statistics, dispositions, other denial reasons, and applied
exemptions, appeal processing statistics, and appeal dispositions are aggregated; the remaining
sections are not implemented yet.

## CSV validation and messages

Import configuration before running the updated worker. It requires the new
`field_messages` field on `raw_data_to_report` (label **Messages**, formatted
long text with summary, like Body). Messages use the plain text format, appear
on the node view, and are hidden from the edit form.

Each processing attempt clears previous messages and checks every component
upload. `CsvValidator::validate()`
streams the CSV one record at a time and checks for 29 columns, matching
`OIP Request Raw Data (FOIA Star submission) (final).csv`. Both the header and
data records are checked. Blank records are skipped; quoted commas, escaped
quotes, and multiline values are supported. Record numbers include the header
and blank records and are not physical line numbers for multiline CSVs.

Validation scans the entire CSV and collects all applicable errors, including
multiple errors on the same record. Each message identifies its CSV record.
Duplicate messages within a record are listed once. Column-count errors include
the expected and actual counts; other checks on that malformed record are
skipped, but later records are still checked. Invalid dates are reported without
running dependent date calculations. CSV rows are streamed; accumulated error
messages and seen request numbers consume memory in proportion to their count.
Missing, unreadable, empty, and non-CSV uploads also
produce messages. Validation failures finish the queue item without generating
XML or changing any existing XML attachment. Correct the CSV and click Generate
XML Report again to retry. Each upload result identifies its component and filename,
with **CSV validated.** for files that pass. Any failure prevents generation of
the single replacement XML; all files are still checked.

Processing messages stay inline up to 1,000 physical lines, including blank
lines. Longer results are saved in full to the optional private Messages file
(`field_messages_file`) as `<nid>_messages.txt`; the Messages field shows a short
download notice instead. This applies to errors, warnings, review notes, and
processing failures. Each queue run clears the previous messages attachment;
subsequent saves replace it or remove it when the result fits inline. The file
is generated automatically and is hidden on the edit form. File access follows
the same report and field permissions as XML attachments. A storage failure
produces a short inline notice and an application log entry, never the full
oversized text. Validation still collects messages in worker memory.

Deploy the field, display, and agency role configuration along with the code,
and rebuild Drupal caches before processing queue items. Local integration
verification for message storage, replacement, cleanup, and access:

```bash
ddev drush php:script docroot/modules/custom/foia_raw_data_to_report/tests/integration/report_messages.php
```

Column checks are grouped in `CsvValidator::validate()` in column order, with
comments describing each rule. The first nonblank record is treated as the
header; its names are not validated. Data records currently require:

- **A (Component):** a nonblank value.
- **B (Request Number):** a nonblank value, unique within that CSV. Comparisons
  are case-sensitive, ignore surrounding whitespace, and preserve leading zeroes.
- **C (Is This a Consultation):** uppercase `Y` or `N`, ignoring surrounding
  whitespace. For `Y`, all columns except A, B, C, I, and K must be blank.
  K may be empty; I is required and validated as a date below.
- **D (Days Allowed):** `20` or `30`, ignoring surrounding whitespace, unless
  C is `Y`. Consultation rows must leave D blank under the Column C rule.
- **E (Exemption 3 Statutes):** optional comma-separated integer IDs from 1
  through 77. Whitespace around IDs is allowed; empty entries are invalid.
  If any ID is 77, F, G, and H must each contain information. Otherwise, all
  three must be blank. A nonblank E also requires a standalone `3` in P's
  comma-separated exemptions. Consultation rows must leave E blank.
  Repeated `77` IDs require F, G, and H to each contain exactly one
  value in curly braces per occurrence, paired in order and separated by commas.
  For example, E `12,77,77` pairs with F `{Statute A}, {Statute "B", amended}`.
  Spaces inside the braces and around separators are optional. Commas and
  double quotes inside braces are literal. Values cannot contain braces.
  These examples show cell contents. Standard CSV escaping still applies
  when saving the file. A single 77 uses plain text in F–H.
- **F (Other Exemption 3 Statutes):** when nonblank, requires code 77 in E.
- **G (Information Withheld):** when nonblank, requires code 77 in E and data in F.
- **H (Case Citation):** when nonblank, requires code 77 in E and data in F and G.
- **I (Date Initially Received):** required, including for consultations. Must
  be a valid calendar date in `MM/DD/YYYY` order (single-digit months and days
  are also accepted), on or before September 30 of the report node's Year.
  Earlier years are allowed; surrounding whitespace is ignored.
- **J (Date Perfected):** optional, with the same date format as I. If provided,
  must be on or after I and on or before September 30 of the report node's Year,
  and M must contain uppercase `S`, `C`, or `E`. Consultation rows must leave
  J blank under the Column C rule.
- **K (Date Completed):** optional unless N contains a disposition. If provided,
  must be a valid date in the same format as I and J, between October 1 of the
  previous year and September 30 of the report node's Year, inclusive. Must not
  precede J when J is provided; equality is allowed. Applies to consultations too.
- **L (Days Tolled):** optional non-negative integer, requiring J when populated.
  If K is populated, cannot exceed working days after J through K (J excluded,
  K included). Same-day completion allows zero. Weekends and the supplied
  holidays are excluded. With K blank, only the integer and J requirements apply.
- **M (Track):** may be blank unless J is populated, in which case uppercase
  `S`, `C`, or `E` is required by the Column J check. Independently, uppercase
  `G` in S requires uppercase `E` in M, even if J is blank. Surrounding
  whitespace is ignored.
- **N (Disposition Reason):** required when K is populated and C is `N`.
  Code `12` requires data in O. Codes `1`, `2`, `3`, `4`, `5`, and `7` require
  J to be populated; codes `8` and `9` require J to be blank. Codes are matched
  exactly after trimming surrounding whitespace. The Column K check still
  requires a completed date whenever N is populated.
- **O (Disposition "Other" Reason):** when nonblank, requires code `12` in N.
  This complements the Column N rule requiring O when N is `12`.
- **P (Disposition Exemption(s) Applied):** optional comma-separated
  alphanumeric entries, allowing whitespace around entries. Required for N =
  `3`; nonblank P requires N = `2` or `3`. A standalone exemption `3` requires
  information in E, complementing the existing E-to-P requirement.
- **Q (Request for Expedited Processing - Date Received):** optional date in
  the same format as I, J, and K. Must be on or before September 30 of the
  report node's Year; earlier years are allowed.
- **R (Request for Expedited Processing - Date of Determination):** optional
  unless Q, S, or T is populated. Uses the same date format as Q and must fall
  between October 1 of the previous year and September 30 of the report node's
  Year, inclusive. Cannot precede Q when Q is populated; equality is allowed.
- **S (Request for Expedited Processing - Granted/Denied):** when R is populated,
  requires uppercase `G` or `D`, ignoring surrounding whitespace.
- **T (Request for Fee Waiver - Date Adjudication Began):** optional date in
  the same format as Q. Must be on or before September 30 of the report node's
  Year; earlier years are allowed. The existing R rule still requires R when
  T is populated.
- **U (Request for Fee Waiver - Date Adjudication Completed):** optional date in
  the same format as T. Must fall between October 1 of the previous year and
  September 30 of the report node's Year, inclusive. Cannot precede T when T
  is populated; equality is allowed.
- **V (Request for Fee Waiver - Granted/Denied):** may be blank unless U has a
  date, in which case uppercase `G` or `D` is required. Surrounding whitespace
  is ignored.

`WorkingDays::FEDERAL_HOLIDAYS` embeds all 205 dates supplied in
`federal-holidays.txt`, covering 2008–2026. The file is not read at runtime.
Maintain the constant for future years; dates outside its coverage currently
exclude weekends only. Working-day arithmetic counts whole weeks and a short
remainder rather than looping over every calendar day for each CSV record.

The queue worker passes `field_foia_annual_report_yr` to the validator as its
required second argument. A missing or invalid Year prevents CSV validation
and XML generation, with a message asking for a Year between 1 and 9999.

Checks run in column order, so earlier Column C or E errors take precedence
when a row also violates the F, G, or H rules.

Whitespace-only cells count as blank. Request numbers are kept in a lookup set
while streaming; memory usage grows with the number of distinct request numbers,
without retaining entire records. Duplicate tracking resets for each CSV upload.
Future checks belong in the same method. The reference CSV is not needed at
runtime; its 29-column count is recorded in `EXPECTED_COLUMNS`.

Run validator unit tests with:

```bash
ddev exec vendor/bin/phpunit -c docroot/core/phpunit.xml.dist docroot/modules/custom/foia_raw_data_to_report/tests/src/Unit/CsvValidatorTest.php
```

## Access and private files

Anonymous users cannot view `raw_data_to_report` nodes. Authenticated users
remain subject to existing node and field permissions. CSV paragraph fields and
the report XML field use
`private://`, so direct downloads go through Drupal's file access checks.
The XML worker inherits this scheme from the field configuration. A scoped
file-access hook enforces the report node and field permissions for attached
CSV/XML files even when File Entity overrides core's file access handler. For
paragraph uploads, it follows the parent report and checks that the paragraph
revision is actually attached. Detached or historical paragraph uploads cannot
gain download access through the current report. Before a paragraph is saved,
the authenticated uploader can access their own temporary CSV in the dedicated
`private://request_data_tool/components/` directory so the upload widget works.

Before importing this configuration on a server, configure
`$settings['file_private_path']` to a persistent writable directory outside the
web root. The local DDEV default is `files-private/` at the repository root.
Rebuild caches after changing the private path. These changes apply to new
uploads; no existing files are migrated.

## Component CSV uploads

The report remains unique per Agency and keeps its existing Year and single XML
field. `field_component_uploads` is an unlimited Paragraphs reference to
`raw_data_component_upload`. Each paragraph contains:

- Required `field_agency_component`, reusing the existing paragraph field storage.
- Optional when saving, single-value `field_request_data_csv`, accepting CSV files only and
  storing them privately.
- Optional when saving, single-value `section_ix_xi_data`, also accepting private CSV files.

A subset of the agency's components is allowed. At least one upload is needed
for processing; reports can otherwise be saved without uploads. Duplicate
components and components belonging to another agency are rejected by entity
validation and checked again by the queue worker. Missing components/files also
produce processing messages.

The component autocomplete is limited to the parent report's agency and refreshes
when Agency changes. Existing component-selection views depend on the report
node URL, so this bundle uses a dedicated selection handler supporting unsaved
reports. The shared component field storage and other paragraph bundles are not
changed.

Import the exported configuration and rebuild caches before running the queue.
The old node-level CSV field is replaced, with no migration of existing uploads.
This follows the pre-launch assumption that existing upload content is disposable.
The queue payload includes the parent node ID, requester UID, and a unique
notification ID. Edits during processing are not
locked or snapshotted. CSV conversion produces one partial annual report XML document
only after every component upload passes validation.

Local integration verification (creates and removes temporary fixtures):

```bash
ddev drush php:script docroot/modules/custom/foia_raw_data_to_report/tests/integration/component_uploads.php
```

Browser and regression verification:

```bash
ddev behat -f RawDataToReport.feature
```

## Exemption 3 statute aggregation

After validation, `StatuteAggregator` streams each component CSV in a separate
pass, one record at a time. Component identity comes from the paragraph, not
Column A. Each distinct built-in statute ID in Column E counts once per
request row. Every occurrence of code 77 counts for its paired statute
description; agency totals sum the component counts. No request rows are retained.

`StatuteAggregator::STATUTES` embeds statute names, information withheld, and
case citations from `Exemption 3 Codes (003).csv`. Citation continuation rows
are joined with spaces. Codes 66, 75, and 77, which are absent from that CSV,
retain their original placeholder descriptions with empty withheld/citation
values. The source CSV is not needed at runtime.

Codes 1-76 use only the embedded details and are grouped by numeric ID. Code
77 uses the trimmed Other Statute description in F; different descriptions
produce separate entries. Repeated descriptions share an entry and each
occurrence increments its usage count, including within one request. When 77
is repeated, F-H are decoded as brace-delimited lists and paired by position.
Only code 77 reads Information Withheld from G and
Case Citation from H, retaining distinct nonblank values joined with newlines.
Withheld text populates `foia:ReliedUponStatuteInformationWithheldText`; citations
populate `nc:Case/nc:CaseTitleText` (or `N/A` when empty). Memory grows with
distinct statutes, components, and text values, rather than total CSV rows.

`XmlReportBuilder` receives summaries, not CSV files. It adds
`foia:Exemption3StatuteSection` after `foia:DocumentFiscalYearDate`, with `ES1`,
`ES2`, etc. definitions followed by component usage associations and an `ORG0`
agency total for each statute. Only components with nonzero usage get an
association. No statutes produces an empty section. Names and citation text
are escaped as XML text. Read failures abort generation before an existing XML
file is replaced. The existing `foia_export_xml` module is unchanged.

## Processed request statistics

`RequestStatisticsAggregator` makes a separate streaming pass after validation,
retaining only four counters per component. Only rows with a nonblank Column I
count, excluding consultations (Column C is Y). Rows without statute codes
remain eligible. Consultations, appeal-only rows, and other rows without
Column I are excluded from all counters in both ProcessedRequestSection and
ProcessedRequestComparisonSection. Consultation statistics are calculated
separately. Headers and
blank records are skipped using the same rules as validation.

- Pending at start: I is before October 1 of the previous year.
- Received: I is within the fiscal year, including both boundaries.
- Processed: K is within the fiscal year, including both boundaries.
- Pending at end: K is blank (including whitespace-only cells).

Agency totals sum each counter across components. Both component and overall
counts must satisfy `pending start + received - processed = pending end`.
A mismatch or read failure raises a processing exception before the existing
XML is replaced. Normal CSV validation already enforces the date constraints
that make this equation hold. Header-only uploads produce four zero counts.

The builder adds `foia:ProcessedRequestSection` after the statute section.
Each uploaded component gets `PS1`, `PS2`, etc., and the agency total gets
`PS0`. All four quantities are emitted, including zeroes. Corresponding
`foia:ProcessingStatisticsOrganizationAssociation` elements reference those
statistics using `foia:ComponentDataReference` and link to `ORG1`, `ORG2`, etc.
or agency `ORG0` using `nc:OrganizationReference`.

## Request disposition statistics

`DispositionAggregator` streams each validated CSV in a separate pass, keeping
12 counters per component and summing them for the agency overall. Each data
row with a nonblank Column N counts once for that code. Blank dispositions,
headers, and blank records do not contribute. Date eligibility is enforced by
existing CSV validation (a disposition requires a completion date in the report
fiscal year). Header-only components retain all twelve zero counts.

`DispositionAggregator::DISPOSITIONS` embeds the twelve labels from
`ID_Disposition.txt`; the file is not needed at runtime. Codes 1–3 map to the
FullGrant, PartialGrant, and FullExemptionDenial quantity elements. Codes 4–12
map to `NonExemptionDenial` entries using the XML reason codes from the example
and existing exporter: `NoRecords`, `Referred`, `Withdrawn`, `FeeRelated`,
`NotDescribed`, `ImproperRequest`, `NotAgency`, `Duplicate`, and `Other`.
These XML codes differ from the mapping file's human-readable labels.

`foia:RequestDispositionSection` follows the processed request section. Each
component receives `RD1`, `RD2`, etc., and the overall agency receives `RD0`.
All twelve quantities, including zeroes, and their `RequestDispositionTotalQuantity`
sum are output. `RequestDispositionOrganizationAssociation` links each RD ID
through `ComponentDataReference` to its corresponding ORG ID through
`OrganizationReference`. Unknown nonblank codes or read failures raise a
processing exception before any existing XML is replaced.

## Other denial reasons

`OtherDenialReasonAggregator` streams Column O, counting each nonblank value
once per request. It trims surrounding whitespace but preserves case,
punctuation, and internal whitespace, including multiline text. Numeric-looking
reasons remain text. Distinct reasons are sorted by text for stable output.
Agency counts sum each reason's usage across components. Memory grows with the
number and length of distinct reasons, not with repeated request rows.

`foia:RequestDenialOtherReasonSection` follows the disposition section. Each
component has a `ComponentOtherDenialReason` (`CODR1`, `CODR2`, etc.) containing
reason descriptions and usage counts. The agency entry (`CODR0`) includes the
summed count for every distinct reason. Each entry has a
`ComponentOtherDenialReasonQuantity` equal to the sum of its usage counts,
matching the example (two reasons used 1 and 3 times give a total of 4).
Components with no reasons have zero totals and no reason entries.
`OtherDenialReasonOrganizationAssociation` links each CODR entry to its ORG
organization. Text is escaped safely when written to XML. Blank records and
headers are skipped; read failures abort generation before XML replacement.

## Applied exemptions

`AppliedExemptionsAggregator` streams Column P in a separate pass, splits each
nonblank cell on commas, trims each code, and normalizes letters to uppercase.
Each distinct exemption counts once per request, so `5,7a,7A` increments 5 and
7(A) once each. Blank cells, headers, and blank records do not contribute.
Fourteen counters per component cover 1–6, 7(A)–7(F), 8, and 9; agency counters
sum the component values. Unknown codes raise a processing exception before
existing XML is replaced rather than being silently omitted.

`foia:RequestDispositionAppliedExemptionsSection` follows the Other denial
reason section. Each `ComponentAppliedExemptions` has `RDE1`, `RDE2`, etc., or
agency `RDE0`. `AppliedExemption` elements contain the example's labels such
as `Ex. 5` and `Ex. 7(A)` plus `AppliedExemptionQuantity`. Zero-count exemptions
are omitted; components with no exemptions retain their empty container and
organization association.
`ComponentAppliedExemptionsOrganizationAssociation` links each RDE entry to
its corresponding ORG entry. No total across exemptions is emitted, because a
single request may use several exemptions. Memory retains only counters, not
request rows. Existing CSV validation continues to run before aggregation.

## Processed appeal statistics

`AppealStatisticsAggregator` streams X (Appeal Date Received) and Y (Appeal
Date Closed), retaining four counters per component and summing agency totals.
Rows with both dates blank do not contribute. Dates use the existing
month/day/four-digit-year format, including single-digit months and days.

- Pending at start: X precedes October 1 of the previous year.
- Received: X falls within the fiscal year, including both boundaries.
- Processed: Y falls within the fiscal year, including both boundaries.
- Pending at end: X is populated and Y is blank.

Both component and agency counts must satisfy
`pending start + received - processed = pending end`. Because X and Y do not
have separate CSV validation rules yet, the accumulator rejects invalid dates,
Y without X, Y preceding X, and X after year-end. A populated Y outside the
fiscal year makes these counters fail the balance check; such rows must be
reviewed rather than silently omitted or reported with adjusted totals.
Errors raise processing exceptions before any existing XML is replaced.

`foia:ProcessedAppealSection` follows the applied exemptions section. It uses
the same four `ProcessingStatistics` quantities as requests, with IDs `PA1`,
`PA2`, etc. and agency `PA0`. `ProcessingStatisticsOrganizationAssociation`
links each PA ID to its corresponding ORG ID. Components with no appeals have
four zero quantities. Request statistics continue to use distinct PS IDs.

## Appeal dispositions

`AppealDispositionAggregator` streams Column Z and counts the four specified
outcomes using integer codes: 1 = `Affirmed on Appeal`, 2 = `Partially Affirmed
& Partially Reversed/Remanded`, 3 = `Completely Reversed/Remanded on Appeal`,
4 = `Appeal Closed for Other Reason`. Nonblank values must be a single code
1-4; the former text labels are rejected. Surrounding whitespace is ignored.
Blank cells, headers, and blank records do not contribute. Each populated row contributes once;
agency counters sum the component counters. No additional date filter is applied
by this accumulator. Existing validation and appeal date checks still run first.
Unrecognized nonblank outcomes or read failures abort generation before the
previous XML is replaced.

`foia:AppealDispositionSection` follows the processed appeal section. It emits
Affirmed, Partial, Reversed, and Other quantities and their
`AppealDispositionTotalQuantity` sum, including zeroes for components without
outcomes. IDs `AD1`, `AD2`, etc. and agency `AD0` link to their corresponding ORG
IDs through `AppealDispositionOrganizationAssociation`. Only four counters per
component are retained in memory.

## Appeal applied exemptions

The queue reuses `AppliedExemptionsAggregator` with zero-based column 28 (AC)
for appeal exemptions, independently of Column P's request counts. It splits
commas, trims surrounding whitespace, normalizes letter case, and counts each
exemption once per row. For example, `5,7a,7A` contributes one count each to
5 and 7(A). Blank cells, headers, and blank records are skipped. Unknown codes
(including malformed separators or empty list entries) stop generation before
an existing XML attachment is replaced.

`foia:AppealDispositionAppliedExemptionsSection` follows the appeal disposition
section. `ComponentAppliedExemptions` IDs `ADE1`, `ADE2`, etc. and agency `ADE0`
contain nonzero `AppliedExemption` entries with labels such as `Ex. 5` and
`Ex. 7(A)` and their quantities. Agency counts sum the component counts.
`ComponentAppliedExemptionsOrganizationAssociation` links each ADE entry to
its corresponding ORG entry. Empty components retain their container and
association, but no zero-count exemption entries. No combined total is emitted.
Request exemptions continue to use a separate section and RDE IDs.

## Appeal non-exemption denials

`AppealNonExemptionDenialAggregator` streams Column AA and maps the 11 CSV
integer reason codes (1-11) to XML labels using its `REASONS` constant. Comma-separated
reasons are trimmed and counted once per distinct reason per row. Blank
cells are ignored; invalid codes stop generation with the component and CSV
record in the error message. Agency counts sum all component counts.

`AppealNonExemptionDenialSection` follows the appeal exemptions section.
Each component and the agency have an `AppealNonExemptionDenial` entry with
all 11 reason counts, including zero counts, matching the example XML.
`ANE1`, `ANE2`, etc. reference the component organizations; `ANE0` references
`ORG0` for the agency. No combined total across reasons is emitted.

## Appeal other denial reasons

`OtherDenialReasonAggregator` also streams Column AB (column index 27). Unlike
Column O, appeal reasons are split on commas. Surrounding whitespace and empty
entries are ignored; each distinct reason counts once per row. Text is retained
without a code mapping, preserving case and internal whitespace. Agency counts
sum the component counts, and reasons are sorted by text for stable output.

`AppealDenialOtherReasonSection` follows the appeal non-exemption denial section.
It includes reason descriptions and counts for each component and the agency,
plus `ComponentOtherDenialReasonQuantity` as the sum of usage counts. `ADOR1`,
`ADOR2`, etc. link to component organizations; `ADOR0` links to `ORG0`. Empty
components retain a zero total and an organization association.

## Appeal response times

`AppealResponseTimeAggregator` uses Columns X and Y. Rows without an Appeal
Date Received are excluded; a closed date without a received date is rejected.
The start is the later of Appeal Date Received and October 1 of the previous
year. The end is Appeal Date Closed, or September 30 of the report year when
Y is blank.
Elapsed working days exclude the starting day and include the ending day;
same-day completion is zero. Weekends and federal holidays do not count.

Day-frequency maps keep memory independent of the number of rows. They yield
the exact median (averaging the middle pair for even counts), average rounded
to two decimals, minimum, and maximum. The agency uses combined frequencies,
not averages of component statistics. Empty components report N/A for all
four statistics.

`AppealResponseTimeSection` follows the appeal other-reasons section, using
`ART1`, `ART2`, etc. for components and `ART0` for the agency, associated with
their Organization entries. XML averages always display two decimal places.

## Oldest pending appeals

`OldestPendingAppealAggregator` streams rows with a nonblank Column X and a
blank Column Y. It retains only the ten earliest received dates per component
and the ten earliest across the agency. Repeated dates remain separate items;
fewer than ten pending appeals produce only the items available.

Pending days are elapsed working days from the actual received date through
September 30 of the report year, without clamping to the fiscal-year start.
Same-day receipt is zero days. XML receipt dates use `YYYY-MM-DD`.
`OldestPendingAppealSection` follows the appeal response times, with `OPA1`,
`OPA2`, etc. linked to components and `OPA0` to the agency. Components without
pending appeals retain an empty container and their organization association.

## Processed request response times

`ProcessedResponseTimeAggregator` requires nonblank J (Date Perfected) and
K (Date Completed), with S, C, or E in M. Whitespace-only dates are skipped.
The start is always J; Column I is never used as a fallback. This selection
also applies to information-granted response times and all three increment
sections. Only the information-granted section additionally requires
disposition 1 or 2; increment sections do not filter on Column N. No fiscal-year
clamping or Days Tolled subtraction is applied. Invalid dates or an end
before its start stop generation with a contextual error.

`WorkingDays` shares the existing federal holiday constant and calculation with
CSV validation: exclude the start day, include the end day, skip weekends and
listed holidays. The calendar currently covers 2008–2026 and must be maintained.
Day-frequency maps provide exact medians, averages, minima and maxima without
retaining individual rows. Agency statistics use combined frequencies per track.

`ProcessedResponseTimeSection` follows oldest pending appeals. `PRT1`, `PRT2`,
etc. reference component organizations; `PRT0` references the agency. Each has
Simple, Complex and Expedited response-time elements, empty for unused tracks.
Statistics below one use the corresponding `DaysCode` element with `LT1`;
otherwise `DaysValue` is used, with averages formatted to two decimal places.
The less-than-one comparison occurs before average rounding.

Report-generation exceptions are appended after validation messages in the
node's Messages field as plain text. The worker reloads the stored node before
saving the message so unsaved file-field changes are not persisted accidentally.
The exception is rethrown to preserve Drush logging and queue retry behavior.
Each new attempt clears previous messages as before.

## Information granted response times

`InformationGrantedResponseTimeSection` uses the same accumulator and XML writer
as processed response times, with `information_granted_only` enabled to select
Column N codes 1 and 2. Completed dates, track selection, working days, empty
tracks, agency weighting, two-decimal averages, and `LT1` handling are unchanged.
The section follows processed response times and uses `IGRT1`, `IGRT2`, etc.
for components and `IGRT0` for the agency. Associations retain the example's
`ProcessedResponseTimeOrganizationAssociation` element name.

## Simple response-time increments

`aggregateSimpleIncrements()` shares the processed-response CSV reader and
working-day calculation. It includes perfected, completed requests with Track S regardless of
Column N, including a blank disposition. Zero-day completions count in 1–20. The thirteen bins
include both endpoints, followed by the open-ended 401+ bin. Agency counts
sum component counts.

`SimpleResponseTimeIncrementsSection` follows information-granted response
times. Every component and the agency have all thirteen `TimeIncrement`
entries (including zero counts), followed by `TimeIncrementTotalQuantity`.
`SRT1`, `SRT2`, etc. refer to components and `SRT0` refers to the agency.

## Complex response-time increments

`aggregateComplexIncrements()` uses the same thirteen bins and working-day
calculation as simple increments, selecting Track C instead of S. Completed
requests contribute regardless of Column N; zero-day responses count in 1–20.
All bins, including zero counts, and their sum are emitted for every component
and the agency. `ComplexResponseTimeIncrementsSection` follows the simple
section and uses `CRT1`, `CRT2`, etc. and agency `CRT0` organization references.

## Expedited response-time increments

`aggregateExpeditedIncrements()` selects Track E, using the same calculation,
unrestricted disposition selection, thirteen bins, zero counts, and totals as simple and
complex increments. Zero-day responses count in 1–20.
`ExpeditedResponseTimeIncrementsSection` follows the complex section, with
`ERT1`, `ERT2`, etc. linked to components and `ERT0` linked to the agency.

## Pending perfected requests

`PendingPerfectedRequestsAggregator` includes rows with J populated and K blank,
separated by Track S, C, and E. There is no disposition filter. Age is working
days from J through September 30 of the report year, excluding the start day
and including the end day, without fiscal-start clamping or toll subtraction.
The shared `WorkingDays` calendar excludes weekends and federal holidays.

Frequency maps provide counts, exact medians, and averages per component and
across all agency rows. Empty tracks emit quantity 0 and literal `N/A` in both
median/average value elements; populated averages have two decimals unless
they end in .00, which is omitted for whole-number output. Same-day
ages remain numeric zero. `PendingPerfectedRequestsSection` follows expedited
increments and uses `PPR1`, `PPR2`, etc. and agency `PPR0` organization links.

## Oldest pending requests

`OldestPendingRequestAggregator` selects rows with I and J populated and K blank,
without track or disposition filters. Pending age uses the shared working-day
calendar from the actual received date through fiscal year-end, excluding the
start day and including the end day. Prior-year time is included.

At most ten items are retained per component and for the entire agency, sorted
by ascending perfected date (J), then ascending receipt date (I) for ties.
Duplicate rows remain separate entries. Empty components retain their empty container
and association. `OldestPendingRequestSection` follows pending perfected
requests, with ISO receipt dates and `OPR1`, `OPR2`, etc.; `OPR0` is the agency.
The oldest-appeal section also uses the shared working-day calendar.

## Expedited processing

Rows with nonblank Column X (Appeal Date Received) are excluded from all
expedited-processing counts, for both components and agency totals.

`ExpeditedProcessingAggregator` counts uppercase G and D in Column S as granted
and denied. With both Q and R present, adjudications taking at most ten calendar
days also increment the timely counter. Elapsed calendar days include weekends
and holidays, with a minimum interval of one day.
Same-day determinations qualify. Blank R still counts the outcome, but not a
timely adjudication. Invalid or reversed dates produce contextual exceptions.

`ExpeditedProcessingSection` follows oldest pending requests. All three counts,
including zeros, appear for each component and the agency. `EP1`, `EP2`, etc.
and `EP0` link to their Organization entries. Agency counts sum components.

## Fee waivers

`FeeWaiverAggregator` counts uppercase G and D in Column V for every component
and sums those counts for the agency. Other values and blank cells do not
contribute. No track or disposition filter is applied to outcome counts.
Adjudication summaries use T and U, substituting fiscal year-end for blank U.
`FeeWaiverSection` follows expedited processing, emitting both granted and
denied quantities even when zero. `FW1`, `FW2`, etc. reference components;
`FW0` references the agency through `FeeWaiverOrganizationAssociation`.

For appeal rows (Column X populated), CSV validation requires E–P and T–W
to be blank. Q, R, and S may contain expedited-processing data and retain
their date and dependency checks. Appeal rows are exempt from the rule that
S = G requires M = E, since M must remain blank on these rows.

## Personnel and cost

`PersonnelAndCostSection` follows fee waivers. Every uploaded component and
the agency have the six personnel and cost values sourced from Section IX-XI
Columns A-D, with calculated staff and cost totals. `PC1`, `PC2`, etc. and
agency `PC0` link to Organization entries through
`PersonnelAndCostOrganizationAssociation`.

## Fees collected

`FeesCollectedAggregator` uses Section IX-XI Column E for each component's
fees, with agency fees summed across components. `FeesCollectedCostPercent`
is fees divided by the matching `TotalCostAmount` from personnel and cost,
multiplied by 100 and rounded half-up to two decimal places, without a percent-sign suffix. The agency
ratio uses total agency fees divided by total agency costs. A zero total cost
produces `0.00`, even when fees are nonzero. Fee amounts are rounded half-up
to at most two decimal places, with trailing zeros removed. Exact decimal arithmetic
avoids floating-point rounding. Column W in the raw request CSV no longer
supplies this section. Existing FC/ORG links and zero-count entries remain.

## Subsection use

`SubsectionUsedSection` uses Column F (Subsection (c) Exclusions) from each
component's Section IX-XI CSV for `TimesUsedQuantity`. Agency quantities sum
component quantities with exact integer arithmetic. Zero values remain present.
`SU1`, `SU2`, etc. and agency `SU0` retain the existing Organization links through
`SubsectionUsedOrganizationAssociation`. These values are collected in the same
pass as personnel, cost, and fee totals.

## Subsection posting

`SubsectionPostSection` uses Section IX-XI Column G for `PostedbyFOIAQuantity`
and Column H for `PostedbyProgramQuantity`. Agency quantities sum component
quantities using exact integer arithmetic, including zeros. `SP1`, `SP2`, etc.
and agency `SP0` retain Organization links through
`SubsectionPostOrganizationAssociation`. These values are collected in the
same pass as personnel, cost, fee, and exclusion totals.

## Backlog

`BacklogAggregator` counts rows whose request or appeal interval exceeds the
working days allowed in Column D (exactly that many days does not qualify).
Rows with blank Days Allowed are excluded from both counts. Only requests
with blank K and appeals with blank Y contribute. Requests require a nonblank J and use only J as their start date; I is not
used as a fallback. Empty or whitespace-only J excludes a request. Appeals use X. Both intervals end on September 30 of the report year.
Whitespace-only closing dates are treated as blank. Actual start dates are
retained, including prior fiscal years. No track or disposition filter applies.
Rows without a start date for the relevant item are skipped.

`BacklogSection` follows subsection posting, emits both counts including zeros,
and associates `BK1`, `BK2`, etc. and agency `BK0` with Organization entries.
Agency counts sum component counts. Appeal response-time summaries now also
use working days, retaining their existing fiscal-start clamp and year-end
fallback; backlog intervals use X through fiscal year-end for open appeals.

## Processed consultations

`ConsultationStatisticsAggregator` streams rows with Column C equal to `Y`.
Column I before October 1 counts as pending at start; October 1 through
September 30 (inclusive) counts as received. Column K within those inclusive
boundaries counts as processed; blank K or K after September 30 counts as
pending at end. Blank I contributes to neither receipt-date counter.

`ProcessedConsultationSection` emits all four counters, including zeros, for
each component and the agency total. `PCN1`, `PCN2`, etc. and `PCN0` link to the
Organization entries through `ProcessingStatisticsOrganizationAssociation`.
Existing CSV validation rules remain in effect, including the restriction on
completion dates outside the fiscal year.

## Oldest pending consultations

`OldestPendingRequestAggregator` also supports a consultation-only listing:
Column C must equal `Y`, Column I must contain a receipt date, and Column K
must be blank. Working days run from the actual receipt date through September
30 of the report year, excluding the receipt day, weekends, and the shared
federal holidays. Dates before the fiscal year are not clamped.

`OldestPendingConsultationSection` follows processed consultations and uses
`OPC1`, `OPC2`, etc. and agency `OPC0` with the usual Organization associations.
Each listing retains at most ten items, ordered by pending working days
(descending), then receipt date (ascending). Duplicate dates remain separate
items. Empty components retain an empty `OldestPendingItems` entry; fewer than
ten items are emitted when fewer qualify. Only ten items per component and
ten agency-wide are retained in memory.

## Processed request comparison

`ProcessedRequestComparisonSection` reuses the existing request statistics:
Column I within the fiscal year supplies `ItemsReceivedCurrentYearQuantity`,
and Column K within the fiscal year supplies `ItemsProcessedCurrentYearQuantity`.
October 1 and September 30 are included. Last-year quantities come from the
previous annual report when available, otherwise default to `0` with notes.
No additional CSV pass is needed.

Each component and the agency have a `ProcessingComparison`, including zero
counts, with `PRC1`, `PRC2`, etc. and `PRC0` linked to Organization entries via
`ProcessingComparisonOrganizationAssociation`. Current-year agency quantities
sum component quantities; prior-year agency quantities use stored report totals.

## Backlogged request comparison

`BackloggedRequestComparisonSection` reuses the request counts from
`BacklogSection` for `BacklogCurrentYearQuantity`. `BacklogLastYearQuantity`
uses the prior annual report when available, otherwise `0` with notes. No additional CSV pass is needed.

Each component and the agency have a `BacklogComparison`, including zero
counts. `BLR1`, `BLR2`, etc. and agency `BLR0` link to their Organization entries
through `BacklogComparisonOrganizationAssociation`.

## Processed appeal comparison

`ProcessedAppealComparisonSection` reuses the received and processed counts
from `ProcessedAppealSection`. Last-year quantities use the prior annual
report when available, otherwise `0` with notes. Each
component and the agency have a `ProcessingComparison`, including zero counts,
with `APC1`, `APC2`, etc. and `APC0` linked to Organization entries through
`ProcessingComparisonOrganizationAssociation`. No additional CSV pass is
needed; the request and appeal comparisons share the same XML formatter.

## Backlogged appeal comparison

`BackloggedAppealComparisonSection` reuses `BackloggedAppealQuantity` from
`BacklogSection` for its current-year count and uses the prior annual report for last year, defaulting to `0` with notes.
Every component and the agency have a `BacklogComparison`, including zeros,
with `ABC1`, `ABC2`, etc. and `ABC0` linked to Organization entries through
`BacklogComparisonOrganizationAssociation`. Request and appeal backlog
comparisons share the same XML formatter and need no additional CSV pass.

### Appeal receipt date validation

Every data row must have exactly one receipt date: Column I for an initial
request or Column X for an appeal. If I is blank, X is required; both blank
produces "Appeal Date Received cannot be blank". The existing Column X
exclusion rule rejects rows containing both I and X.

When populated, X must be a real MM/DD/YYYY date (single-digit months/days are
accepted), no later than September 30 of the report year. Earlier fiscal years
are allowed. Errors identify Column X and the CSV record; the queue adds the
filename and component when saving messages.

Column Y (Appeal Date Closed) may be blank when Z (Appeal Disposition) is blank.
When populated, it must be a valid MM/DD/YYYY date within the inclusive fiscal
year and cannot precede a valid X date. Y requires Z, and Z requires Y; these
presence checks are independent of date validity. All failures identify Column
Y and the record and are collected with other validation messages.

Column Z codes 1 and 2 require a nonblank AA or AC (or both).
Code 4 requires nonblank AA even when AC has data.
Surrounding whitespace is ignored. The numeric codes map to the same XML
outcome counters as the former labels.

Column AB requires nonblank explanatory text when AA contains code `11`
(Other) as a complete comma-separated entry. Whitespace around entries is ignored; code 6 (ImproperRequest) does not
trigger this rule. Failures identify Column AB and the CSV record.

Nonblank Column AC requires Column Z to be 1 or 2, ignoring surrounding
whitespace. Blank AC adds no disposition requirement. Errors identify Column AC and the record.

## Completion notifications

New queue items record the user who clicks Generate XML Report and a unique
notification ID. Successful XML generation, validation failure, and XML
processing exceptions store a personal notification. On the requester's next
normal HTML GET page visit, it becomes a Drupal status/error message linking
to the report. No email is sent and no polling is performed. Rebuild Drupal's
cache after deploying these service definitions (`ddev drush cr` locally).

Delivery checks current node view access and suppresses deleted/inaccessible
reports. AJAX and non-HTML requests do not consume notices. Notices and delivery
receipts expire after 30 days; receipts suppress repeated failure notices for
retries of the same queue item. A successful retry supersedes an unread failure.
Older queue items without requester metadata still process normally but cannot
notify a user. Notification storage failures are logged without altering XML
processing or queue retry behavior.

## Section IX-XI upload

Each component paragraph supports two single-file private CSV uploads. Both
are optional when saving drafts but required for queued XML processing:
`field_request_data_csv` (help: Component Raw Data Report) and
`section_ix_xi_data` (help: Section IX-XI Data). The second upload follows the
same private download access rules, CSV extension restriction, and upload size
settings as the first. It appears after the original upload on edit and view
displays. Its presence and contents are validated; Columns A-D populate personnel
and cost XML totals. Existing paragraphs need the second file when edited.
Import the field and display configuration before running the updated code.

## Section IX-XI CSV validation

The first nonblank record must exactly match the eight header names and order
from `OIP FY23 Section IX-XI Datav final.csv`, stored in
`SectionDataCsvValidator::HEADERS`. Exactly one nonblank data row must follow.
All eight cells are required: A-E accept decimal notation (including whole
numbers), and F-H require integers. Optional signs and surrounding
numeric whitespace are accepted; scientific notation, separators, currency,
and blank cells are rejected. Headers are not trimmed. UTF-8 BOMs and blank
lines are ignored, and record numbers include blank lines.

The queue checks both CSVs for every component, collects all errors with file,
component, record, and column context, and retains the existing XML if either
file fails. Successful files receive `CSV validated.` messages. Section IX-XI
Columns A-D populate the personnel and cost section.

## Personnel and cost from Section IX-XI data

Queue processing now supplies `PersonnelAndCostSection` with Column A full-time
employees, Column B equivalent full-time employees, Column C processing costs,
and Column D litigation costs. Total staff is A+B and total cost is C+D.
Agency quantities sum the corresponding component values. Existing PC/ORG
references and zero values are preserved. Exact decimal arithmetic uses the
existing Brick Math dependency, avoiding floating-point rounding or integer
overflow. Personnel and cost XML values are rounded half-up to at most two
decimal places, with trailing zeros removed. Totals are summed at full precision
before output rounding; fee ratios also use the unrounded totals.
Section IX-XI columns E-H supply fees and subsection statistics.

## 2025 example XML additions

PersonnelAndCostSection, ProcessedConsultationSection, and ProcessedRequestSection
end with an empty FootnoteText element after their organization associations.
ExpeditedProcessing and FeeWaiver entries include AdjudicationMedianDaysValue
and AdjudicationAverageDaysValue after granted/denied quantities. Calendar days
are counted from Q to R for expedited processing; working days from T to U for fee waivers,
excluding the start date and including the end date. Missing completion dates
use September 30 of the report fiscal year. Only granted/denied outcomes
contribute; expedited processing continues to exclude appeal rows. Agency
summaries combine interval frequencies rather than averaging component results.
The new XML values use at most two decimal places, with N/A when both outcome
counts are zero. The within-ten-days counter still requires an actual R date.

## Numeric Column AA appeal denial reasons

Column AA accepts comma-separated integer codes 1-11, with surrounding
whitespace ignored. Former text labels, out-of-range values, and empty list
entries are rejected during CSV validation. Each distinct code counts once
per row; component counts sum to the agency total. XML labels stay unchanged:

| CSV code | XML reason code |
|---|---|
| 1 | NoRecords |
| 2 | Referred |
| 3 | Withdrawn |
| 4 | FeeRelated |
| 5 | NotDescribed |
| 6 | ImproperRequest |
| 7 | NotAgency |
| 8 | Duplicate |
| 9 | InLitigation |
| 10 | ExpeditedDenial |
| 11 | Other |

Nonblank AA requires Z to be 1, 2, or 4. Code 11 requires explanatory text in
AB. Existing requirements for Z codes 1, 2, and 4 remain in effect.

## Nonblocking CSV review notes

`CsvValidator::validateWithNotes()` returns separate `errors` and `notes` lists
from one streaming pass. The existing `validate()` method still returns errors
only. Queued processing appends notes beneath the file validation result in
`field_messages`, including CSV record and column context. Notes alone do not
block XML generation; errors retain their existing blocking behavior.
Disposition 2 in Column N with blank (including whitespace-only) Column P
produces a review note. Disposition 3 still requires exemptions as an error.

RequestDenialOtherReasonSection includes every component represented by the
validated upload paragraphs. When a component has no other-denial reasons, it
contains one OtherDenialReason with description N/A and quantity 0, and a
ComponentOtherDenialReasonQuantity of 0. The same applies to an empty agency
total. Organization associations remain present for all entries.

AppealResponseTimeSection emits N/A for all four statistics when no appeal
rows contribute to a component, or to the agency overall. Agency statistics
combine available appeal intervals and ignore empty components. Actual zero-day
intervals remain numeric zero (including the average); nonzero averages retain
two decimal places. Eligibility requires Column X; blank Y uses fiscal year-end.
Columns Z-AC are not required for response-time eligibility.

OldestPendingRequestSection ranks the ten earliest Column J dates per component
and across the agency, breaking equal perfected dates by earliest Column I.
OldItemReceiptDate and pending working days continue to use Column I. Blank or
whitespace-only J rows are excluded. The consultation-only listing retains its
existing selection without requiring J.

Expedited-processing adjudication intervals have a minimum of one calendar day:
zero-day intervals are counted as one before calculating component and agency
averages and medians, including when a missing R uses fiscal year-end. This
minimum does not apply to fee-waiver intervals. The within-ten-days counter
still requires an actual determination date and includes same-day outcomes.

ExpeditedProcessingSection uses elapsed calendar days (including weekends and
holidays) for adjudication median, average, and the within-ten-days counter.
Intervals have a minimum of one day. Missing R uses fiscal year-end for median
and average, but does not contribute to the within-ten counter. Ten calendar
days is inclusive. Fee waivers and other sections continue using working days.

## Previous annual report comparisons

The four request/appeal processed/backlog comparison sections look up the
annual_foia_report_data node for the same Agency and report year minus one.
Components match paragraph field_agency_component entity IDs in
field_foia_requests_va, field_admin_app_via, and field_foia_xiia. Agency totals
use the prior report's stored overall fields, including components absent from
the current upload. Missing report/component/field data defaults to 0 and adds
nonblocking notes to field_messages. Multiple matching reports or duplicate
component paragraphs are treated as ambiguous, with 0 defaults and notes.
Lookup exceptions are caught so queue processing can continue. Prior fields
must contain nonnegative integer quantities; no historical data is modified.

CSV validation requires a nonblank determination date in R whenever Q and S
both contain data. Whitespace-only cells are treated as blank. This applies to
initial requests and appeals; existing date-format, fiscal-year, and date-order
checks continue to apply. Q alone does not require R.

Nonblank AB now requires the exact code 11 (Other) among the comma-separated
AA entries. Other AA codes can accompany 11. Whitespace-only AB is blank;
whitespace around AA codes is ignored. This complements the rule requiring
AB whenever AA contains 11.

## Empty component entries in appeal sections

ProcessedAppealSection, AppealDispositionSection,
AppealDispositionAppliedExemptionsSection, AppealNonExemptionDenialSection,
AppealDenialOtherReasonSection, AppealResponseTimeSection, and
OldestPendingAppealSection omit components with only zero/N/A values or no
pending items. Their organization associations are omitted with them. Filtering
is section-specific; existing organization IDs and agency-overall entries remain.
Request, consultation, comparison, and root Organization entries are unchanged.
An oldest-pending appeal with a receipt date is retained even when its age is 0.
