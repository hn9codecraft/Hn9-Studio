# HN9-M22-AUTO-OUTPUT

Sprint: M22 — Work-wise AI boxes, auto-tested keys and usage page
Started: 2026-12-12
Completed: 2026-12-12
STATUS: PASS — NOT MERGED

Follow-up after the owner's PC test (same branch, not merged): the Usage page now follows the AI-Speech layout, including a Per Project section with step chips and Show Calls. AI services cards sit three across on a desktop. A design system (tokens, section cards, stat tiles, chips, badges) is applied to the shell, AI services, and Usage. Navy and gold stay the brand; step and status colours are the soft tints from the reference.

New migration: `2026_12_12_000005_add_call_detail_to_story_ai_usage_events.php` (action, cached units, reasoning units, duration). Run `php artisan migrate` again.

Tests after this follow-up: 1149 passed, 2 skipped, 18302 assertions. `npm run build` passed. Node tests: 21 passed. No new Composer or npm packages. No real provider calls.

Follow-up on dfbf122 (owner PC, Chrome): a step with no saved row now shows the provider that already runs that work (xAI for text, images and video when that key is the one in use; ElevenLabs for voice when that is still the default), with the masked key and a Current tag. No row is written and routing is unchanged. API key fields are no longer password inputs, so Chrome does not fill the login password, and a field the user has not typed shows no error and is not saved. Tests after this fix: 1150 passed, 2 skipped, 18338 assertions. Node tests: 22 passed. No new migration.

Follow-up on voice boxes set to xAI: the catalog default for voice_en, voice_hi and voice_gu on xAI is `grok-tts`, the id the xAI sound adapter and response normalizer already use. A saved row with a null model shows that id as the auto model, so the box no longer asks for a model id. Gujarati stays labelled Experimental, and a voice step whose box says xAI is sent to xAI (Gujarati only when Experimental is on). A saved key that does not start with `xai-` shows "This does not look like an xAI key" and "xAI API keys start with xai-". Connection tests map HTTP 400 and 422 to Key rejected. Connection failures and 5xx stay Could not reach. Tests after this fix: 1154 passed, 2 skipped, 18394 assertions. `npm run build` passed. Node tests: 23 passed. No new migration. Commit: `b53b725723ab3189e6813b93513aecbc7f8b242a`.

Follow-up on the owner's plan row and budget badge: a grok-4.3 plan call was stored at $0 because the dispatcher keeps a routing estimate, and xAI's adapter price map is empty, so that estimate is 0. The Usage page now prices a stored 0 from the xAI text rates ($1.25 in / $2.50 out per 1M) using the row's real token counts. New rows are priced the same way at log time. The sample row (3652 in, 1539 out) is about $0.008413. No migration. The project header badge uses the budget's own currency. A USD 4 budget shows `$0.00 / $4.00`, with the rupee equivalent in parentheses. Tests after this fix: 1155 passed, 2 skipped, 18410 assertions. `npm run build` passed. Node tests: 25 passed.

Follow-up on xAI image, video and voice: a zero routing estimate is replaced from the configured rates when the row is logged (image $0.02, video lite $0.02 per second, TTS $0.015 per 1K characters). Pre-call estimates use those same rates, so the budget guard still blocks. The Quick start 40 second video figure follows the Video box. xAI lite is $0.80, not Runway's $4.80, because a 40 second story is not one clip and xAI rejects a clip longer than 15 seconds. No new migration. Tests after this fix: 1157 passed, 2 skipped, 18442 assertions. `npm run build` passed. Node tests: 25 passed.

Follow-up on character pictures: the image prompt now starts with the project visual style and Look & Feel (mood, lighting, colours), then who, look, clothing, personality and the other character fields. The old "neutral studio lighting" line is gone, so a cartoon style is not drawn as a photograph. Style pictures use the same order. Scene videos use a separate prompt builder and were left as they are. No new migration. Tests after this fix: 1158 passed, 2 skipped, 18466 assertions. `npm run build` passed. Node tests: 25 passed.

Follow-up on xAI sound: Check progress now finishes a job whose MP3 is already in `hn9/voice/pending/`, moves the file into private storage, and sets the sound to pending review. It does not call xAI again. The Sound form shows `grok-tts` when that language is on xAI, and the ElevenLabs voice warning appears only when ElevenLabs is the provider. No new migration. Tests after this fix: 1160 passed, 2 skipped, 18496 assertions. `npm run build` passed. Node tests: 27 passed.

#### HUMAN SUMMARY

AI services now has seven boxes, one for each kind of work. Pick a platform, paste a key, and press Save. The app checks the key with a free test. The same key can be reused in another box without pasting it again. A key already written in `.env` still wins and cannot be deleted from the page. Voice Gujarati stays on ElevenLabs unless you knowingly choose xAI (Experimental).

Usage shows calls, spent money, and a separate "Reserved (queued, not sent)" figure. Prices can be edited. A price already set with a `STORY_COST_*` value in `.env` stays read-only.

Do this on your PC (the branch is not merged):

1. `git fetch origin` and check out `m22/work-wise-ai-boxes`.
2. Start Laragon (MySQL). From `HN9-AI-Studio/Backend`, with PHP on PATH, run `php artisan migrate`. Never run `php artisan db:seed` without `--class`. No new seeder is required. Default prices are inserted by the migration.
3. Refresh the app (Ctrl+F5) and open AI services. You should see 7 boxes: Story text, Character images, Style images, Video clips, Voice English, Voice Hindi, Voice Gujarati.
4. In a box, choose Auto-detect or the platform, paste the key, press Save. The app checks the key with a free test and shows Connected, Key rejected, or Could not reach. Luma and Seedance show "Saved; checked on first generation".
5. To reuse the same key (for example xAI for text, images, video, and English or Hindi voice), pick that platform in the other box and press Save without pasting again.
6. Keep Voice Gujarati on ElevenLabs unless you knowingly choose "xAI (Experimental)".
7. Delete removes only that box's choice. Tick "Also delete the saved key" only when no other box uses it. A key set in `Backend\.env` cannot be deleted from the page.
8. Open Usage. Pick dates, see cost by step, platform, project, and day. Check the Prices table (amounts are estimates) and correct them from the provider pricing pages if needed. Set the USD to INR rate there unless `STORY_COST_USD_INR` is already set in `.env`.
9. Keep a budget on each project. Real generations cost money. Nothing runs automatically.
10. Nothing in `Backend\.env` has to change. Optional cleanup after you are done with the old worktree: `cd C:\laragon\www\Hn9-Studio; git worktree remove --force ..\Hn9-Studio-m19`.

#### FULL TECHNICAL RESULT

Preflight: PASSED for this cloud run. `main` and `origin/main` were `13ff778b2779f3289d8c84f6b056ef31ffc29138` (Merge branch `m21/xai-grok-providers`). `HN9-M21-AUTO-OUTPUT.md` STATUS is PASS — MERGED. Working tree was clean. `phpunit.xml` forces sqlite `:memory:` and a throwaway `APP_KEY`. The Windows worktree and the AI-Speech-Generator folder are not on this machine and were not touched. No MySQL connection was opened. No live provider call was made.

Docs verification (official pages, checked 2026-12-12):

- Claude keys are shown as `sk-ant-…`: https://platform.claude.com/docs/en/get-api-key
- OpenRouter keys use the `sk-or-` prefix (`sk-or-v1-…`): https://openrouter.ai/docs/api-reference/authentication
- OpenAI project keys use `sk-proj-`. A bare `sk-` is treated as OpenAI but ambiguous: https://developers.openai.com/api/docs/guides/api-keys and https://developers.openai.com/api/reference/overview
- xAI example keys start with `xai-`: https://docs.x.ai/docs/rest-api-reference/management/auth
- Google / Gemini API keys start with `AIza`: https://docs.cloud.google.com/docs/authentication/api-keys
- OpenAI text default `gpt-6.3-astra`: https://developers.openai.com/api/docs/models/gpt-6.3-astra
- OpenAI image default `gpt-image-2.5-flare`: https://developers.openai.com/api/reference/resources/images/methods/generate/
- Gemini text default `gemini-3.8-flash`: https://aistudio.google.com/api-reference
- xAI text `grok-4.3`, image `grok-imagine-image`, video `grok-imagine-video-1.5-lite`, and the prices already in `config/story_cost.php`: https://docs.x.ai/developers/pricing
- Runway `gen4.5`, Luma `ray-3.2`, Seedance `dreamina-seedance-2-0-260128`: existing `config/story_video.php`
- ElevenLabs English/Hindi `eleven_multilingual_v2`, Gujarati `eleven_v3`: existing `config/story_voice.php`

Unconfirmed, so not auto-detected (the dropdown is required): ElevenLabs, Runway, Luma, Seedance / BytePlus. Claude text, OpenRouter text, Gemini image, and xAI voice have no single default model in this codebase, so those boxes ask you to type the model id.

Design decision: one encrypted key per platform stays in the existing `provider_settings` row (`key = api_key`, `is_secret = true`, Laravel `encrypted` cast). A new `ai_work_step_settings` row stores only the platform, optional model, optional voice id, and the Gujarati experimental flag. A key reused by several boxes is stored once. The existing overlay, Test connection, masking, and `APP_KEY` encryption keep working. No secret is copied into the step table.

`.env` interaction: a non-empty `.env` key still wins over a saved key for that platform. The box shows "Key from .env" and Delete removes only the box choice. A box choice wins over `STORY_TEXT_PROVIDER`, `STORY_IMAGE_PROVIDER`, `STORY_VOICE_PROVIDER_*`, and, for video, is placed first in the preferred order. With no box, those selectors and the old routing are unchanged. Gujarati uses xAI only when the Voice Gujarati box is xAI with Experimental, or `XAI_TTS_GUJARATI_EXPERIMENTAL=true`.

Implementation:

- `ProviderKeyDetector` maps the confirmed prefixes. Longest prefix wins. `sk-` is OpenAI with `ambiguous: true`.
- `GET/PUT/DELETE /api/v1/ai-work-steps` are admin-only through `AiProviderPolicy`, throttled like provider credentials. Save encrypts the key, refreshes the runtime overlay, then auto-tests with `ProviderConnectionTester`. Luma and Seedance stay `not_verifiable` and make no HTTP call.
- `WorkStepResolver` is a per-request singleton, cleared by `refreshRuntime()`. Precedence is request provider, then the box, then the `.env` selector, then the old default.
- The overlay adds the chosen model to `models` / `image_models` and the voice id to the voice settings when `.env` left those empty, so OpenAI/Gemini image can register and ElevenLabs can receive a voice without writing `.env`.
- Video: a set box is put first in `preferredOrder()`. Later providers keep their old order.
- `StoryPriceBook` is what `StoryCostEstimator` reads. A non-empty `STORY_COST_*` environment value wins, then an edited price row, then the config value. Estimates for plan and images use the box or, when no box is set, the single enabled provider, so an xAI-only setup is priced as xAI.
- Usage events go to `story_ai_usage_events`. Recording is try/catch and does not fail a generation. Older video spend is still read from `story_usage_ledger_entries`. Text, image, and voice history starts at M22. Queued video stays in reserved and is not added to spent. `cost/summary` keeps its old fields and adds `reserved_display` and `reserved_label`.
- The AI services page shows the seven boxes and keeps the old per-provider cards under "Advanced: keys by platform". Usage is a new admin page at `/usage`.

Files created:

- `HN9-AI-Studio/Backend/config/ai_work_steps.php`
- `HN9-AI-Studio/Backend/database/migrations/2026_12_12_000001_create_ai_work_step_settings_table.php`
- `HN9-AI-Studio/Backend/database/migrations/2026_12_12_000002_create_story_ai_usage_events_table.php`
- `HN9-AI-Studio/Backend/database/migrations/2026_12_12_000003_create_ai_model_prices_table.php`
- `HN9-AI-Studio/Backend/database/migrations/2026_12_12_000004_create_app_settings_table.php`
- `HN9-AI-Studio/Backend/app/Exceptions/WorkStepException.php`
- `HN9-AI-Studio/Backend/app/Models/AiWorkStepSetting.php`
- `HN9-AI-Studio/Backend/app/Models/StoryAiUsageEvent.php`
- `HN9-AI-Studio/Backend/app/Models/AiModelPrice.php`
- `HN9-AI-Studio/Backend/app/Models/AppSetting.php`
- `HN9-AI-Studio/Backend/app/Support/ProviderKeyDetector.php`
- `HN9-AI-Studio/Backend/app/Support/WorkStepCatalog.php`
- `HN9-AI-Studio/Backend/app/Support/WorkStepResolver.php`
- `HN9-AI-Studio/Backend/app/Support/WorkStepRuntimeOverlay.php`
- `HN9-AI-Studio/Backend/app/Services/AiWorkStepService.php`
- `HN9-AI-Studio/Backend/app/Services/AiUsageService.php`
- `HN9-AI-Studio/Backend/app/Services/StoryAiUsageRecorder.php`
- `HN9-AI-Studio/Backend/app/Story/Services/StoryPriceBook.php`
- `HN9-AI-Studio/Backend/app/Http/Controllers/Api/V1/AiWorkStepController.php`
- `HN9-AI-Studio/Backend/app/Http/Controllers/Api/V1/AiUsageController.php`
- `HN9-AI-Studio/Backend/app/Http/Requests/UpdateAiWorkStepRequest.php`
- `HN9-AI-Studio/Backend/app/Http/Requests/UpdateAiUsagePricesRequest.php`
- `HN9-AI-Studio/Backend/tests/Feature/WorkStepUsageTest.php`
- `HN9-AI-Studio/Frontend/src/components/providers/WorkStepBox.jsx`
- `HN9-AI-Studio/Frontend/src/pages/UsagePage.jsx`
- `HN9-AI-Studio/Frontend/src/services/workStepService.js`
- `HN9-AI-Studio/Frontend/src/services/workStepForm.js`
- `HN9-AI-Studio/Frontend/src/services/workStepForm.test.js`
- `HN9-AI-Studio/Frontend/src/services/usageService.js`
- `HN9-AI-Studio/Frontend/src/services/usageFormat.js`
- `HN9-AI-Studio/Frontend/src/services/usageFormat.test.js`
- `HN9-M22-AUTO-OUTPUT.md`

Files modified:

- `HN9-AI-Studio/Backend/app/Providers/AppServiceProvider.php`
- `HN9-AI-Studio/Backend/app/Services/ProviderCredentialService.php`
- `HN9-AI-Studio/Backend/app/Services/ExecutionOrchestrator.php`
- `HN9-AI-Studio/Backend/app/Support/RuntimeProviderCredentials.php`
- `HN9-AI-Studio/Backend/app/Story/Support/StoryRoleProvider.php`
- `HN9-AI-Studio/Backend/app/Story/Support/StoryVoiceProviderSelector.php`
- `HN9-AI-Studio/Backend/app/Story/Video/Adapters/XaiStoryAudioAdapter.php`
- `HN9-AI-Studio/Backend/app/Story/Video/StoryVideoProviderOrchestrator.php`
- `HN9-AI-Studio/Backend/app/Story/Video/StoryVideoEngine.php`
- `HN9-AI-Studio/Backend/app/Story/Services/StoryCostEstimator.php`
- `HN9-AI-Studio/Backend/app/Story/Services/StoryPlannerService.php`
- `HN9-AI-Studio/Backend/app/Story/Services/StoryCharacterReferenceService.php`
- `HN9-AI-Studio/Backend/app/Story/Services/StoryStyleReferenceService.php`
- `HN9-AI-Studio/Backend/app/Story/Services/StoryUsageService.php`
- `HN9-AI-Studio/Backend/app/Story/Services/StorySpendService.php`
- `HN9-AI-Studio/Backend/routes/api/v1.php`
- `HN9-AI-Studio/Backend/tests/Feature/StoryRouteSmokeTest.php`
- `HN9-AI-Studio/Frontend/src/pages/ProvidersPage.jsx`
- `HN9-AI-Studio/Frontend/src/routes/AppRoutes.jsx`
- `HN9-AI-Studio/Frontend/src/components/layout/Sidebar.jsx`

API:

- `GET /api/v1/ai-work-steps`
- `PUT /api/v1/ai-work-steps/{step}`
- `DELETE /api/v1/ai-work-steps/{step}` (`remove_key`)
- `GET /api/v1/ai-usage`
- `PUT /api/v1/ai-usage/prices`
- Existing `provider-credentials` routes are unchanged.

Database: four new tables. No old migration was edited. No column was added to an old table.

Tests (sqlite `:memory:`, `Http::preventStrayRequests()`, `Http::fake` only). New file `WorkStepUsageTest` (17 tests, 162 assertions) covers scenarios 1–18: detector prefixes, encrypted xAI save with one models probe, key reuse, Claude rejected on an image box, dropdown conflict and unknown key, Runway via dropdown, 401 / connection error / 429 / Luma and Seedance, delete and 409, `.env` key wins, resolver precedence, Gujarati experimental, plan generation hits the faked xAI endpoint after save, budget 422 and stale preview 409 with zero HTTP, xAI estimates and edited-vs-env prices, usage rows, IST day filter, reserved kept out of spent, member 403, price edits, and migration down/up. `StoryRouteSmokeTest` now expects the five new admin routes.

Build: `npm run build` passed (existing chunk-size warning only). `node --test` for `productionClips.test.js`, `workStepForm.test.js`, and `usageFormat.test.js`: 20 passed, 0 failed (13 existing clip tests plus 7 new helper tests).

Migration required: YES. On the owner's PC, from `HN9-AI-Studio/Backend`: `php artisan migrate`. This cloud run has no MySQL, so migrate was not run here.

Security: new routes use the existing admin policy. Guest is 401, member is 403. Keys stay in `provider_settings` with the encrypted cast. Responses show the last 4 characters only. Validation errors do not echo the key. `.env` keys are not deleted. `APP_KEY` was not changed. No `.env` file was committed.

Regression:

- Baseline on this machine, before the code change, with PHP 8.3 and FFmpeg installed: 1132 passed, 2 skipped, 18006 assertions. The known skip is `StoryProductionPlanSchemaTest` (SQLite cannot add CHECK constraints). The second skip is `StorySubtitleBurnRealFfmpegTest` because the configured Gujarati font file is not on this Linux machine. On the owner's PC that font exists, so the previous sprint's 1133 passed / 1 skipped still applies there.
- After: 1149 passed, 2 skipped, 18290 assertions. The 17 new tests are the difference. The same two skips remain. No previously passing test failed.
- Provider filter: 352 passed (1731 assertions). The two extra names are new tests whose names contain "provider".
- Story filter: 520 passed, 2 skipped (15113 assertions). One of those skips is the font test above.
- Xai filter: 21 passed (137 assertions), including three new xAI box tests.
- `StoryCostBudgetTest`: 12 passed (78 assertions), same count as M21.
- WorkStep filter: 17 passed (162 assertions).
- Usage filter: 37 passed (301 assertions).

Live validation: NOT REQUIRED. Provider/API calls: 0.

Open issues:

- ElevenLabs, Runway, Luma, and Seedance key prefixes are not in the official key pages used above, so they are not auto-detected.
- Claude, OpenRouter, Gemini image, and xAI voice have no default model. The box asks for the model id.
- xAI `GET /v1/models` is still the probe from M21 and was not re-confirmed on a models index page.
- Gujarati TTS on xAI still needs the Experimental pick or `XAI_TTS_GUJARATI_EXPERIMENTAL`.
- Text, image, and voice usage history starts at M22. Older video spend is included from the existing ledger.
- This branch was not merged. The owner tests it first.

#### GIT INTEGRATION

Sprint Branch: m22/work-wise-ai-boxes
Commit: 3f661f8c5c989438ed2ce4669a145b35e71f50d3
Commit Message: feat(m22): add work-wise AI boxes, auto-tested keys and usage page
Files Committed: the files listed above. `.env`, `logs/`, `Frontend/dist`, `vendor/`, and `node_modules/` were not staged.
Secret Scan: test placeholders only (`xai-test-key-1234`, `sk-ant-test-key-1234`, `sk-or-v1-test-key-1234`, `sk-proj-test-key-1234`, `sk-plain-test-key-1234`, `AIza-test-key-1234`, `env-placeholder`, `rw-live-test-key-1234`, `luma-test-key-1234`, `seedance-test-key-1234`). No real keys, no `.env`, no private key, no `C:\Users\` path.
Branch Push: origin/m22/work-wise-ai-boxes
Origin/Main Re-sync: not merged. This run was told not to merge into main and not to push main.
Post-Sync Tests: origin/main was still 13ff778 when the branch was cut. Full suite and filters above were run on the branch.
Merge: NOT PERFORMED
Main Push: NOT PERFORMED
Local Main: 13ff778b2779f3289d8c84f6b056ef31ffc29138 (unchanged)
Origin/Main: 13ff778b2779f3289d8c84f6b056ef31ffc29138 at the start of this run
MySQL Migrate: user step (`php artisan migrate` from `HN9-AI-Studio/Backend` after checkout)
Working Tree: only ignored local files (`.env` created empty so PHPUnit would not warn, `vendor/`, `node_modules/`, `Frontend/dist/`)
Force Push: NO
Status: PASS — NOT MERGED

Blockers:
Next Sprint: owner tests `m22/work-wise-ai-boxes` on his PC, then merges when satisfied.
