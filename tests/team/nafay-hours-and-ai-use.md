# Effort log and AI-use record (Muhammad Nafay Hassan, 24I-3095)

Owner of area 1: static analysis, white-box testing, mutation and the CI quality gate. Also wrote two browser use cases on Rafay's shared Playwright fixtures.

## Estimate versus actual

The estimates were set before the work started. PERT is (optimistic + 4 × most likely + pessimistic) / 6. The member-verified total is the figure recorded in the final report. Hours were not logged per work package, so only the total is compared.

| Work package | Optimistic | Most likely | Pessimistic | PERT expected |
| --- | ---: | ---: | ---: | ---: |
| PHP tests, coverage and decision table | 9 h | 11 h | 15 h | 11.3 h |
| Mutation and survivor analysis | 5 h | 7 h | 10 h | 7.2 h |
| SonarQube and CI | 5 h | 7 h | 10 h | 7.2 h |
| Two browser use cases | 6 h | 7 h | 8 h | 7.0 h |
| Evidence, report and viva | 3 h | 4 h | 5 h | 4.0 h |
| **Total** | **28 h** | **36 h** | **48 h** | **36.7 h** |

| Measure | Hours |
| --- | ---: |
| PERT expected total | 36.7 |
| Member-verified actual total | 33.4 |
| Variance | −3.3 |

Agent run time (CI, Infection and Docker builds) is machine time and is not included in the member's hours.

## AI-use record

| # | Tool | Purpose | Output | What was checked or changed |
| --- | --- | --- | --- | --- |
| 1 | OpenAI Codex | Rule and test design for checkout eligibility, name boundary, return status and permissions | `tests/team/WhiteBox/CheckoutEligibilityTest.php`, `LaptopLoanRulesTest.php`, `CheckoutEventTest.php` | Ran PHPUnit with Xdebug path coverage on synthetic SQLite fixtures. Checked each MC/DC pair against the 32-row MCC table by hand. |
| 2 | OpenAI Codex | Infection configuration, the two custom mutators and survivor analysis | `tests/team/mutation/*`, `infection.json5`, survivor table in `white-box-evidence.md` | Read each of the 24 retested survivor diffs, classified them, and confirmed both custom mutants fail on a test assertion (not an error). |
| 3 | OpenAI Codex | SonarQube runner and GitHub Actions gate | `run_sonar.py`, `check_coverage.php`, `check_mutation.py`, `.github/workflows/sqe-quality.yml` | Verified the required status check on `main`, the failing 254-character read-back on PR #3 and GitHub's `blocked` merge state. Confirmed the workflow has no `continue-on-error` or `|| true`. |
| 4 | OpenAI Codex | Two browser use cases (checkout and return) | `tests/team/browser/*` | Ran the Chromium suite against the local MariaDB stack and checked the saved borrower, due date and history after each flow. |
| 5 | Claude Code (Claude Opus 5.5) | Audit of the report and repository against the course manual, then closing the gaps it found | `WhiteBox/LoanBranchCoverageTest.php`, stricter `check_coverage.php`, gated `deploy` job, threshold justification, this log | Ran the white-box suite in the Docker test image (100% statement and branch coverage on all seven scoped methods), reran Infection, and reproduced the one excluded compiler branch with a standalone Xdebug probe before excluding it. |

## Prompts

Codex prompt history is kept by the member for the viva. The Claude Code session was started with these instructions:

1. "check that either all the things are completed and the report is complete and everything is in the report or not" (with the manual, the report and the repository link).
2. "for more details you can go and check the work space".
3. "Yes, fix them" (approving the list of gaps).
