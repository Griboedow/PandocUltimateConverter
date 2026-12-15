# Import, export and CI regression checks

These checks extend the audit of commit
`5a6a49a35b2f454e5d5fa6dcc2ed978ca1a25eab`. They exercise the
stored result as well as successful execution of the conversion tools.

## Coverage and environments

| Check | What must be true | CI environment |
| --- | --- | --- |
| `pipeline-regressions.php` | PDF, scanned PDF and DOC pass through the production converter, real upload stash, FileRepo and edit API; page text, image bytes, cleanup and retry sources are correct | MW 1.42–1.46 |
| Concurrent upload workers | Both independent MW processes finish a real initial SHA lookup before uploading; different bytes never overwrite, identical bytes do not create an extra current or archived image | MW 1.42–1.46 |
| Failed upload lock release | The failing uploader stays alive while another process acquires the same filename lock and uploads successfully | MW 1.42–1.46 |
| `confluence-regressions.php` | The real migration job follows Cloud and Server API routes, fetches 51 attachments across two batches, retains 50 exact uploaded files, reports one HTTP 403, continues, and preserves local pages/categories | MW 1.42–1.46 |
| Background LLM failure | One real local HTTP refusal disables polishing for subsequent pages; both pages retain complete raw content and exactly one revision | MW 1.42–1.46 |
| `llm-persistence.php` | Empty, refused and truncated replies from OpenAI/Claude fixtures leave article text, latest revision and history unchanged; successful controls create exactly one complete revision | MW 1.42–1.46 |
| `export-regressions.php` | HTML, DOCX, ODT, EPUB, RTF and PDF preserve both chapters, table text, literal links and an actual image; internal links land on the correct native destinations | MW 1.43–1.46, `CapitalLinks=true` and `false`, alongside Echo/Moderation |
| `browser_runner.py` | MediaWiki API must become ready; PHP stays alive for the browser suite; server/client exit codes, signals and timeouts cannot become success | Standalone supervisor tests and every browser job |
| Windows archive regression | DOCX nested archive paths survive a longer temporary-directory path | Windows/PHP 8.3 |

Current Moderation requires MW 1.43 or later. MW 1.42 is covered by the real
import, upload, Confluence and LLM scripts in `Tests/e2e-mw`, without installing
an incompatible Moderation version.

The PHPUnit suite in `phpunit-e2e.xml.dist` uses MediaWiki stubs and real
conversion binaries. The maintenance scripts above use an installed MediaWiki
database and real files. Browser tests additionally exercise the HTTP/UI path.
They are separate layers and must not be reported as interchangeable coverage.

## Running the real-wiki checks

Use a **disposable installed wiki**. These scripts create pages, users, revisions
and repository files. Load PandocUltimateConverter, create the `Admin` account,
enable uploads, and configure working Pandoc and LibreOffice executables. PHP
needs GD, cURL, DOM, ZIP, mbstring and the database driver. Import checks also
require Poppler and Tesseract with English OCR data.

```sh
export MW_INSTALL_PATH=/path/to/disposable/wiki
php tests/pipeline-regressions.php --artifacts=/tmp/puc-pipeline
php tests/confluence-regressions.php --mode all --artifacts=/tmp/puc-confluence
php tests/llm-persistence.php --artifacts=/tmp/puc-llm
```

For Cloud mode, first map `puc-fixture.atlassian.net` exclusively to
`127.0.0.1` in the test machine's hosts file. The script starts its own loopback
HTTP fixture and refuses Cloud mode when that mapping is absent. `--mode server`
is available for local machines without the mapping, but does **not** count as
Cloud coverage. No real Confluence account, model provider or credential is used.

Export verification needs Python 3, `pypdf` and `pdftotext`. On Ubuntu these are
provided by `python3-pypdf` and `poppler-utils`. Select the Python installation
containing `pypdf` with `PUC_PDF_PYTHON` if needed:

```sh
PUC_PDF_PYTHON=/usr/bin/python3 php tests/export-regressions.php \
  --expected-capital-links=true --artifacts=/tmp/puc-export
```

Run the export check once with `$wgCapitalLinks = true` and once with it set to
`false` before MediaWiki bootstrap, passing the matching `--expected-capital-links`
argument. CI asserts both the effective configuration and actual title comparison
against its requested matrix value. The manifest records both. The document
oracle reads native ZIP/XML, HTML, RTF fields
and PDF annotations; it does not use Pandoc to read back its own output. PDF
destinations are checked against independently extracted heading coordinates,
and the embedded image is checked pixel for pixel.

The RTF check exposed missing bookmarks in otherwise valid exports. The export
Lua filter now adds native RTF bookmarks and local hyperlink fields, retaining
the original label formatting. Other output formats follow the existing path.

## Browser lifecycle and failure evidence

Install and load the Vector skin from the matching MediaWiki release branch and
set `$wgDefaultSkin = 'vector-2022'`. A core Git checkout contains no installed
skin; the browser job installs Vector explicitly. The toolbar check opens its
Tools menu and requires an actual visible export link.

```sh
python3 -m unittest discover -s tests/ci -p 'test_*.py' -v
cd tests/playwright
npm ci
npx playwright install chromium --with-deps
MW_BASE_URL=http://127.0.0.1:8080 MW_ADMIN_USER=Admin MW_ADMIN_PASS=example \
  python3 ../ci/browser_runner.py --server-root "$MW_INSTALL_PATH" \
  --artifacts=/tmp/puc-browser -- npx playwright test
```

The supervisor owns PHP and Playwright in the same CI step. Readiness requires
an actual `query.general` API response, not an installer or login page. It does
not restart PHP or rerun failed tests. Browser login must establish the expected
registered session. Browser downloads must retain document/table content.
ODT text is read from its native XML because the Pandoc 3.5 ODT reader loses
table header text present in the generated file.

The browser CI server requires the OPcache extension enabled. It starts PHP with
`-d opcache.jit=disable -d opcache.jit_buffer_size=0`, leaving ordinary OPcache
enabled. Before starting Playwright it fetches a temporary PHP endpoint from the
same HTTP process and saves `php-runtime.json`: process ID, `cli-server` SAPI,
PHP/Zend versions, loaded extensions, selected INI settings and actual
`opcache_get_status(false)` JIT status. The job fails if this is another process,
OPcache is disabled, or JIT is still enabled/on. The endpoint is removed during
cleanup; the snapshot contains neither environment variables nor `phpinfo()`.
The supervisor tests also require PHP with OPcache and verify these settings over
real HTTP, including a negative control with function JIT enabled.

Disabling JIT is a provisional runtime workaround following a native `SIGSEGV`
observed in the MW 1.42/PHP 8.2 browser job. The captured signal establishes that
the PHP process crashed; it does not identify the native defect or prove JIT was
the cause. A successful JIT-disabled run is evidence for that configuration,
not a replacement for the failed attempt or a native backtrace.

`server-lifecycle.json` distinguishes a server exit from intentional cleanup and
records both processes' exit codes and signals. Failed tests retain traces,
screenshots, video, request failures and HTML/JSON reports. Artifact names include
`github.run_attempt`; a later successful workflow attempt does not overwrite the
evidence from an earlier failure. Missing required tools fail Linux CI through
`--fail-on-skipped`, and the selected Windows regressions use the same gate.
