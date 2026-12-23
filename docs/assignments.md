# Course assignments

The assignment endpoint uses the existing `OpenAiResponses` integration (`POST https://api.openai.com/v1/responses`, configured with `OPENAI_MODEL`), not a separate Codex endpoint. No new provider, API key, production dependency, or background worker is required.

## Source and evaluation

- Available, authenticated courses with a TXT source have an assignment. Questions for the existing seven TXT-backed courses live in `config/scorm.php`; course 8 retains its original question. Future sources use a course-title-specific question until an authored question is configured.
- The server accepts 200–6000 Unicode characters after trimming edge whitespace. Course ID is required; posted scores, questions and detection fields are ignored.
- `CourseChunkSearch::forAssignment()` sends the whole cleaned TXT when its estimated size fits `AI_FULL_TEXT_MAX_TOKENS` (default 20,000). Larger texts use up to eight cached chunks selected using the assignment question, independently of the submitted answer. This prevents an off-topic answer from steering the evidence. Q&A keeps its original search coverage settings.
- Detection and grading run in parallel. Below the configured flagging threshold, the grading result evaluates accuracy /35, understanding /30, completeness /25, and clarity /10. The server validates each integer score and sums the four criteria, with a normal final score of at least 1. Missing or insufficient course evidence is an error, not a guessed grade.
- Feedback includes a summary, criterion reasons, correct points, missing information and improvements, in Armenian.

## Detection and limits

The percentage is a **heuristic estimate**. It cannot establish who wrote the answer or how much of it came from a generator. There is no validated Armenian accuracy claim. OpenAI [withdrew its text classifier for low accuracy](https://openai.com/index/new-ai-classifier-for-indicating-ai-written-text/) and documented limitations on short and non-English texts. The [RAID evaluation](https://aclanthology.org/2024.acl-long.674/) also found that detection performance can change across generators and editing methods.

The detector first reports quoted indicators of assistant boilerplate, formulaic structure, repetitive patterns or generic exposition. It considers alternative human explanations and gives an Armenian reason before estimating the percentage. The instructions distinguish required structure and ordinary Armenian connectors from patterns that persist across edited passages. Spelling, fluency, slang and first-person examples alone carry no verdict.

`AssignmentAnswerAnalysis` compares the answer with the question, course title, headings and selected text. It marks words in matching runs of at least four words, accounting for case, punctuation, invisible formatting and Armenian spelling variants such as և and եւ. Only the detector receives these counts, up to four short examples of overlapping wording, and counts of repeated sentences and openings. The original answer goes to both calls unchanged. Source overlap can matter for the grading rubric, but the local counts never set a percentage or score.

Each indicator must quote the answer verbatim and use a distinct category. At 50% or above, the server also requires two non-overlapping quotes. Each must contain a distinct sequence of four whole words outside the marked source runs. Four words is a guard against treating isolated connectors and short fragments as independent evidence. It has no statistical calibration. Repeated copies of the same wording count once. Unsupported high estimates follow the existing retryable error path and leave the submission unscored. The evidence requirement stays at 50% even when the scoring threshold is configured differently.

Classification is computed on the server:

| Estimate | Stored classification |
| --- | --- |
| 0–29 | `likely_human_written` |
| 30–49 | `suspicious` |
| 50–69 | `potentially_ai_generated` |
| 70–100 | `strong_ai_indicators` |

`ASSIGNMENT_AI_THRESHOLD` defaults to **50**. At or above the threshold, status becomes `flagged`, final score is **0**, the normal grade and feedback remain null, and the already-requested grading result is discarded. Both calls incur usage even for flagged answers. The UI shows the estimate, policy threshold and false-positive warning. Classification bands remain fixed when the configurable flagging threshold changes. Each submission stores the threshold and model used.

This zero-score rule implements the requested business policy; it must not be interpreted as proof of misconduct. The interface warns about automated uncertainty before submission and beside every result.

## Persistence, retries and authorization

Migration: `2026_11_09_000000_create_assignment_submissions_table.php`. Existing `ai_questions` records concern chat Q&A and cannot represent assignment scoring or processing state.

`assignment_submissions` stores user/course foreign keys, question and answer snapshots, detection estimate/classification/reason/quoted indicators, rubric feedback, normal and final scores, model, token usage, status, timestamps, and processing ownership/expiry. API results never expose processing tokens or hashes. GET history and individual results always filter by the signed-in user's ID and final statuses. History uses bounded, 10-item cursor pages.

Reservations lock the user row in a short database transaction, preventing parallel AI evaluations for the same account without holding a transaction during network calls. A unique user/course/submission-hash index prevents duplicate records. The hash incorporates the answer, question, selected evidence, model, threshold and evaluator policy version. Identical successful retries return the saved result without API calls. Failed attempts remain unscored and can retry the same record; a timed lease allows recovery after an interrupted worker. Ownership tokens prevent stale workers from overwriting a reclaimed attempt.

API failures, refusal, incomplete responses, invalid JSON, invented indicator quotes, invalid rubric fields and insufficient evidence produce a retryable error. Partial detection is not saved as a final result. There is no local grading fallback in the current code: a failed evaluation returns an error and remains unscored.

## Limits and operations

- Assignment POST requests have separate per-user limits of 5/minute and 30/day, session authentication and CSRF protection. They do not consume the chat Q&A allowance.
- The browser disables repeated clicks, preserves drafts while switching courses, and times out after twice the configured API timeout plus 15 seconds. Each upstream call uses `OPENAI_TIMEOUT` (45 seconds by default). The database lease lasts twice that timeout plus 30 seconds.
- Both calls reuse strict [Responses API JSON schemas](https://developers.openai.com/api/docs/guides/structured-outputs?api-mode=responses), with additional server-side validation. Inputs are explicitly untrusted data. Keys remain server-side and upstream storage is disabled.
- Token usage is bounded by the 6000-character answer, the context budget above, and a 16,000-token output cap per call (including reasoning). Both normal and flagged answers use two calls; cached successful retries use none. A transient failure completing within 15 seconds may be retried once per call, after a one-second delay. Permanent authentication, model and billing errors are not retried. Successful results store input, cached-input and output token totals from both calls. Failed/invalid evaluations and discarded attempts do not provide a complete billing ledger; no monetary cost calculation is implemented.
- Bump `AssignmentEvaluator::VERSION` when changing prompts/rubric semantics so old successful results are not reused under a new policy. TXT chunking itself is unchanged.
- Local and production Compose configurations pass `ASSIGNMENT_AI_THRESHOLD`, `OPENAI_QA_REASONING_EFFORT` and `AI_FULL_TEXT_MAX_TOKENS`. Q&A uses low reasoning by default; assignment calls use `OPENAI_REASONING_EFFORT` (medium by default). Run `make up` locally (or the existing production deployment procedure) to rebuild images and apply migrations. No course files move into `public/`.

## Verification

`php artisan test` mocks all model requests and covers validation, Armenian source matching, duplicate and overlapping quotes, all classification boundaries, configurable threshold, score tampering, authentication/ownership, source isolation, failures/refusal/incomplete responses, retry deduplication, overlapping requests (including two independent PHP processes against MySQL), expired and stale reservations, pagination and Q&A regression. The base test case blocks stray HTTP requests and replaces the configured API key with a dummy value.

To measure detection quality, compare versions on the same held-out Armenian answers with known provenance. Include short and long responses to each course question, formal human writing, quotations, unedited generations and edited or mixed drafts. Report false flags on human answers, precision among flagged answers, missed AI answers and unscored attempts separately. Keep mixed drafts separate from the two single-author groups. Review disputed zero scores with a person.

The 2026-11-09 review ran the complete suite on SQLite and an isolated MySQL 8.4 instance, plus asset, syntax, configuration and dependency checks. See [the review report](review-2026-11-09.md) for results and limits. No live AI request was made. Heuristic detection quality still requires a separately reviewed, representative Armenian dataset before making any accuracy claim.


## Files added or modified for this change

Added:

- `app/Http/Controllers/Api/AssignmentController.php`
- `app/Models/AssignmentSubmission.php`
- `app/Services/AssignmentEvaluator.php`
- `database/migrations/2026_11_09_000000_create_assignment_submissions_table.php`
- `lang/hy/assignment.php`
- `tests/Feature/AssignmentTest.php`
- `tests/Support/assignment-worker.php`
- `docs/assignments.md`

Modified:

- `app/Http/Controllers/Api/AssistantController.php` — removes the obsolete assignment action; Q&A logic is preserved.
- `app/Http/Controllers/HomeController.php` — exposes course question and localized assignment settings.
- `app/Models/ScormCourse.php` — resolves the server-owned question.
- `app/Providers/AppServiceProvider.php` — separate assignment rate limiter.
- `app/Services/CourseChunkSearch.php` — bounded assignment evidence selection.
- `app/Services/OpenAiResponses.php` — rejects incomplete upstream responses.
- `config/scorm.php` — questions, evidence cap and configurable threshold.
- `routes/api.php` — submission and private history endpoints.
- `resources/js/app.js` — validation, loading, results, history and course-specific draft handling.
- `resources/views/partials/view-course.blade.php` — assignment interface.
- `resources/views/partials/templates.blade.php` — generated result/history markup.
- `tests/Feature/AssistantTest.php` — covers source isolation, quota handling and upstream failures.
- `compose.yaml`, `compose.prod.yaml` — forwards threshold configuration.
- `.env.example`, `.env.prod.example` — documents the threshold.
- `README.md` — current assignment behavior and operations.

Existing unrelated working-tree changes were preserved.
