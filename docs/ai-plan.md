# AI plan: what Claude will do in ProcurPilot

Status: **all six jobs built** (8–9 December 2026). Each one falls back to the non-AI way when AI is off
(`AI_ENABLED=false`), has no key, or fails. Tests never call Claude (`phpunit.xml` turns AI off; fakes stand in).

| Job | Code | Real test |
| --- | --- | --- |
| 1–2 Read tender documents | `app/Support/Ai/TenderReader.php`, `php artisan tenders:ai-read` | Stockport ITT (24 pages): 26 requirements (keyword rules: 113), caught the wrong tender (Medway). $0.24 |
| 3 Read vault documents | `app/Support/Ai/VaultReader.php`, `app/Support/Vault/AiCheck.php`, `php artisan vault:ai-read` | 19 documents, ~$0.02 each. Caught a developer guide uploaded as accounts and another company's slide deck uploaded as a certificate of incorporation |
| 4 Judge eligibility | `app/Support/Ai/EligibilityJudge.php`, wired into `EligibilityRunner` | Stockport SEND, 5 requirements in 15s, $0.03. Met only with a real vault document as proof; promises left for the company; reused while nothing changes |
| 5 Check proof behind "Met" | `app/Support/Ai/ProofChecker.php` (on override) | Caught "Latest accounts" (really a software guide) chosen as proof for Personal Budgets advice, 97% sure. $0.006 |
| 6 Draft with AI | `app/Support/Ai/BidDrafter.php`, `POST tenders/{t}/sections/{s}/draft` | 400-word SEND section in 23s, $0.05. Invented nothing: wrote [TO ADD: …] where there was no evidence and listed 8 gaps. Spots "declare your use of AI" |

Written 8 December 2026.

## Why

Today the app reads documents with keyword rules ("must", "shall", "score"). That fails on wording it
hasn't seen, and it trusts whatever people type. Examples from testing:

- One 24-page ITT became **113 suggested requirements**. About 10 were real. The rest were process
  rules, tie-break rules and scoring maths.
- Lines describing the **council's own legal duty** ("local authorities must…") were marked Mandatory.
- "Quality: worth 70% of the marks" became a requirement instead of scoring information.
- The ITT for one tender (Stockport SEND) was uploaded to a different tender (Medway NHS), and nothing noticed.
- In the vault, a Certificate of Incorporation had an expiry date, and the accounts had the issuer "hello".
  Both were typed by hand.

AI reads the **meaning** of a sentence, not just its words.

## One AI for everything

One Anthropic account, one API key, one bill. The same model (Claude) does every job below. You pay only
for what it reads and writes.

## Jobs

### 1. Read tender documents (highest priority)

For every sentence in the tender pack, decide:

| Question | Possible answers |
|---|---|
| Who has to do it? | The bidder · the council · nobody (background) |
| What is it? | Requirement to prove · submission rule · scoring information · background |
| How is it judged? | Mandatory (pass/fail) · Scored (with weight) |
| Is there a hard rule? | Turnover £X · insurance £X · certificate (e.g. ISO 9001) · years trading · N case studies · none |
| How sure? | Confidence %, and a one-line reason |

Output:

- **Requirements** (only things the bidder must have, do or prove), with short clean titles, the exact quote,
  and where they are (document, page, clause).
- **"How bids are scored"** box: e.g. Quality 60% · Price 30% · Social value 10%. Not requirements.
- **Submission rules** (e.g. "Word/Excel only, via The Chest, no QR codes") as a separate checklist.
- Duplicates merged, and the example numbers in scoring formulas ignored.

### 2. Wrong-document check

When a file is uploaded to a tender, check that the buyer name, reference and title match.
Example warning: *"This document is for Stockport Council, ref 021635, but this tender is Medway Council,
113657-2026. Wrong tender?"*

### 3. Read Evidence vault documents

When a file is uploaded (PDF, Word, scan or phone photo):

1. **Decide the type**: certificate of incorporation, accounts, insurance, ISO certificate, policy, case study, CV…
2. **Fill in the details from the document**, so nobody types them:
   - Certificate of incorporation: company name, company number, date. **No expiry.**
   - Accounts: year end, turnover, profit, accountant.
   - Insurance: insurer, type, cover amount, expiry date.
   - Certificates (ISO, Cyber Essentials…): standard, certifying body, certificate number, expiry date.
3. **Check it belongs to the company**: the company name and number match the Company profile. If not:
   *"This certificate is for another company."*
4. **Flag anything odd**: expired, unreadable, missing pages, dates that don't make sense.

### 4. Judge "Judgement" requirements (later)

For requirements without a hard rule (e.g. "describe your safeguarding approach", "experience delivering
similar services"), read the vault (case studies, policies, CVs) and suggest:
*"Met · 85% sure · Case study: Leeds SEND service 2024, page 2"*. A person still decides.

#### How it works for the user: one click

Today the user opens each requirement, picks a status, types a reason and chooses a proof document. With
81 requirements that is an hour of clicking. With AI:

1. Upload the tender pack. AI finds the real requirements (about 10–15, not 113).
2. Click **Check eligibility**. For every requirement, AI reads what it knows about the vault and:
   - sets the status itself (Met, Partially met, Not met)
   - writes the reason itself
   - attaches the proof itself, with the page and the sentence
3. The dashboard fills in by itself: score, blockers, gaps and scored points.
4. The user reviews each answer and clicks **Agree**, or **Change** with a reason.

Example, when the vault proves it:

> **Met · AI · 88% sure**
> Reason: "Case study 'Kent GP Federation 2025' says the platform integrates with EMIS Web through IM1
> across 40 practices."
> Proof: Case study – Kent GP Federation, page 2 · **[Agree] [Change]**

Example, when nothing proves it:

> **Not met · AI · 95% sure**
> Reason: "Nothing in your vault mentions EMIS Web or GP system integration."
> Fix: "Upload a case study or integration certificate showing EMIS compatibility."

A person still signs off, because:

- AI only knows what's in the vault. Proof that isn't uploaded gives "Not met".
- A wrong "Met" can lose the bid or get the company disqualified.
- Some answers are promises (e.g. "we will pay the Real Living Wage"). AI drafts them; the company commits.

Requirements with a hard rule (turnover, insurance, certificates, years trading) are already checked
automatically today. AI extends automatic checking to everything else.

#### Keeping the cost down

The one-click check must not read every vault document again for every requirement. Instead:

- Each vault document is read **once** when uploaded (job 3), and a short summary of its facts is saved.
- The eligibility check sends AI the **requirements plus those saved summaries**, not the full documents.
  It opens a full document only when a requirement needs the exact page.
- The parts that repeat between checks (instructions, company profile, vault summaries) are
  **cached**, which makes them much cheaper to send again.
- "Check again" only re-judges requirements whose wording or proof changed. The rest keep their answer.

So the one-click check stays around **$0.10–0.20 per tender** on Opus 5.5, the same as the estimates below.
Testing costs don't go up.

### 5. Check the proof behind "Met"

When someone marks a requirement Met and picks a vault document as proof, check that the document actually
supports it. Example: *"You chose 'Health and safety policy' as proof for ISO 9001. That document isn't an ISO certificate."*

### 6. Draft the bid answers

The **Bid** step already has a placeholder button, "AI drafting: coming soon". With AI, clicking
**Draft with AI** on a section would:

1. Read what the council is asking in that section: the requirements it answers, the scoring guidance
   (e.g. "4 = comprehensive detail on all elements") and the word limit.
2. Read the company's evidence: case studies, policies, certificates, CVs, Company profile, past bids.
3. Write a first draft that answers every point, in the order the evaluator marks it, within the word limit.
4. Cite the evidence for each claim, so the **Checks** panel can verify it.
5. Flag what's missing, e.g. *"No evidence for importing pharmacy results. Add a case study, or this
   answer will score low."*

The user then edits and improves it. A strong first draft in minutes instead of a blank page.

Rules:

- **Never invent.** AI may only claim what the evidence shows. If something isn't proven, it says so
  instead of making it up. False claims in a bid can get the company excluded (many ITTs say so).
- **Declare AI use where the tender asks.** Many councils now require it (e.g. the Stockport ITT,
  requirement "bidders are required to declare their use of AI"). The app should spot that requirement
  and remind the user.
- A person signs the bid off in step 7, as now.

Cost (estimate): writing produces more text than checking, so it's the most expensive job, but still small:
about **$0.50–2 for a whole bid** on Opus 5.5, depending on how many sections and words.

#### The full journey with AI

Upload the pack → AI finds the real requirements → AI checks eligibility with proof → the Owner decides
Go / No-Go → AI drafts each bid section → people edit → AI checks every claim against the evidence → sign-off.

### Later ideas

- Suggest search words and rank tenders on **Find tenders** from the Company profile.
- Read clarifications and addenda, and say what changed.

## Safeguards (keep these)

- Everything AI produces is marked **"Read by AI · 92% sure"**. Low confidence is flagged for a closer look.
- **Nothing counts until a person confirms it.**
- Changes need a reason and are marked "Changed by X". Weakening changes need an Owner. (Built.)
- If AI is off or the key is missing, the app **falls back to the keyword rules**.
- Each document is read **once** and the result is saved, so re-running checks doesn't pay again.
- **Measure it**: a test set of 20–30 real tender packs with the right answers marked. Score the app
  against it after every change, e.g. "found 47 of 50 real requirements, 3 wrong".
- Corrections people make are stored (how it was read vs what it was changed to), and become new test cases.

## Cost (estimates, check current prices at anthropic.com/pricing)

Model: **Claude Opus 5.5** (`claude-opus-5-5`). Cheaper models (Sonnet 5.5, Haiku 5.5) can take
simpler jobs once measured.

| Job | Rough cost each (Opus 5.5) |
|---|---|
| Read a ~50-page tender pack | ~$0.30 |
| Read one vault document | ~$0.05 |
| Judge requirements in one eligibility check | ~$0.10 |
| Draft a whole bid (all sections) | ~$0.50–2 |

### Testing: one person running 100 tests

One "full test" = pick a tender, upload its tender pack, let AI read it, upload 2 vault documents, and run
the eligibility check with AI judging.

| One full test | Opus 5.5 | Sonnet 5.5 | Haiku 5.5 |
|---|---|---|---|
| Read the tender pack (~50 pages) + wrong-document check | ~$0.30 | ~$0.15 | ~$0.02 |
| Read 2 vault documents | ~$0.10 | ~$0.05 | ~$0.01 |
| Eligibility check with AI judging | ~$0.10 | ~$0.05 | ~$0.01 |
| **Total per test** | **~$0.50** | **~$0.25** | **~$0.04** |
| **100 tests** | **~$50** | **~$25** | **~$4** |

Cheaper in practice:

- Re-running a check on the **same** tender or document costs nothing extra: each document is read once and saved.
- Testing with only the short published notice (no tender pack) costs about **$0.02** per tender on Opus 5.5.
- Most testing re-uses the same vault documents, so their cost is paid once, not 100 times.

Realistic budget for a tester: **$20–30 on Opus 5.5** for 100 tests. Set a monthly spending limit in the
Anthropic console (e.g. $50) so a mistake can't run up a bill.

### Live use

Example month with 50 active companies: about **$150** on Opus 5.5, **$75** on Sonnet 5.5, **$6** on Haiku 5.5.
Batch mode halves the price for jobs that can wait. **$10 of credit** is enough for testing (~30 tender packs
and ~100 vault documents).

## Data

Tender documents and vault documents are sent to Anthropic to be read. Tender packs are public procurement
papers. Vault documents (accounts, insurance) are the company's own, so tell customers in the privacy notice.

## Setup when ready

1. Create an account at console.anthropic.com and add credit.
2. Put the key in `.env` as `ANTHROPIC_API_KEY=...` yourself. Never paste it in chat or commit it.
3. Build order: job 1 (tender reading) + job 2 (wrong-document check) → job 3 (vault reading) →
   test set and measurement → jobs 4 and 5 → job 6 (bid drafting).
