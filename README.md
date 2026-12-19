# ResuMatch

ResuMatch is a web app that compares a resume with a job description and turns the comparison into a practical match report. It highlights relevant strengths, missing skills and keywords, experience and education alignment, and possible ATS formatting issues so a candidate can decide what to improve before applying.

## Features

- Upload a PDF or DOCX resume (up to 5 MB) and paste a job description.
- Extract resume text in the browser with PDF.js or Mammoth.js.
- Generate an AI-assisted match score, verdict, and breakdown of skills, experience, education, and keywords.
- Separate missing required skills from preferred skills, and show missing or underused job-description keywords.
- Get specific resume recommendations and potential ATS formatting feedback.
- Re-run an analysis and export its report as a PDF.
- Sign in with Google to save, search, sort, open, and delete match history.

## How the score is calculated

The analysis prompt asks the AI provider to score four areas and combine them using these weights:

| Area | Weight |
| --- | ---: |
| Skills | 40% |
| Experience | 25% |
| Keywords | 20% |
| Education | 15% |

The score maps to a match verdict: **Strong** (80–100), **Moderate** (60–79), **Weak** (40–59), or **Poor** (0–39). If the job description does not state an education requirement, education is treated as not applicable and scored as 100 in the rubric.

Scores and recommendations are AI-generated guidance. They are not an employer decision, an official ATS score, or a guarantee of an interview.

## Tech stack

- **Server:** PHP 8+, Composer, a small custom PHP router
- **Client:** PHP-rendered views, vanilla JavaScript, Tailwind CSS
- **Resume extraction:** PDF.js and Mammoth.js
- **AI analysis:** Groq, with a Gemini fallback
- **PDF reports:** Dompdf
- **Accounts and saved history:** Google Identity Services, PHP sessions, MySQL/MariaDB with PDO

## Requirements

- PHP 8 or later with the cURL and PDO MySQL extensions enabled
- Composer
- An API key for at least one configured AI provider (Groq or Gemini)
- MySQL or MariaDB and a Google OAuth client if you want sign-in and saved history
- Node.js/npm only if you plan to rebuild the Tailwind stylesheet

## Run locally

1. Install the PHP dependencies from the project root:

   ```bash
   composer install
   ```

2. Create a root-level `.env` file. Add at least one AI provider key:

   ```dotenv
   GROQ_API_KEY_PRIMARY=your_groq_api_key
   GROQ_API_KEY_SECONDARY=
   GEMINI_API_KEY=your_gemini_api_key

   # Needed for Google sign-in and saved history
   GOOGLE_CLIENT_ID=your_google_oauth_client_id
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_NAME=resumatch
   DB_USER=your_database_user
   DB_PASS=your_database_password

   # Optional when the app is hosted below a URL subdirectory
   ASSET_BASE=
   ```

   Keep `.env` private and do not commit real API keys, OAuth configuration, or database credentials.

   The current AI model defaults are `openai/gpt-oss-120b` for Groq and `gemini-3.8-flash` for Gemini. To override them, set `GROQ_MODEL`, `GROQ_MAX_TOKENS`, or `GEMINI_MODEL` in the PHP process environment.

3. Start PHP's local development server from the project root:

   ```bash
   php -S 127.0.0.1:8000 -t public public/router.php
   ```

4. Open [http://127.0.0.1:8000](http://127.0.0.1:8000).

To rebuild the compiled Tailwind CSS after changing styles:

```bash
npm install
npm run build:css
```

The app also loads some browser libraries from CDNs, so those scripts require a network connection in the browser.

## Database and optional account features

Guest users can run an analysis and export the current result without signing in. Google sign-in and saved history require a configured Google OAuth client and a MySQL/MariaDB database.

This repository does not currently include database migrations or a schema file. Before enabling account/history features, create the `users` and `match_history` tables with the columns used by `public/api/auth/google.php`, `public/api/save-history.php`, and the history endpoints. Configure the OAuth client with the local or deployed application origin.

## Analysis flow

1. The browser extracts text from the selected PDF or DOCX; scanned/image-only PDFs may not contain extractable text.
2. The browser sends the extracted resume text and job description to `public/api/analyze.php`.
3. The server validates the inputs and tries the configured Groq key(s), then Gemini if Groq is unavailable or fails.
4. The provider returns structured analysis data, which is stored in the PHP session and rendered on the results page.
5. A signed-in user can save the report to history. The report can also be exported to PDF using Dompdf.

Inputs must be at least 50 characters and no more than 10,000 characters each. Provider availability, quotas, and the quality of extracted text can affect results.

## API endpoints

| Endpoint | Method | Purpose |
| --- | --- | --- |
| `/api/analyze.php` | `POST` | Analyze resume text against a job description |
| `/api/rerun.php` | `POST` | Repeat the current session's analysis |
| `/api/auth/google.php` | `POST` | Sign in or register with Google |
| `/api/save-history.php` | `POST` | Save the current result for the signed-in user |
| `/api/get-history.php` | `GET` | Fetch the signed-in user's saved analyses |
| `/api/delete-history.php` | `POST` | Delete one of the signed-in user's saved analyses |
| `/export-pdf.php` | `GET` | Generate a PDF for the current session result |

The analysis endpoint accepts JSON with `resumeText`, `jobDescription`, and optional `jobTitle` and `company` fields.

## Project structure

```text
public/                 Front controller, API endpoints, JavaScript, CSS, PDF export
src/                    PHP router and Tailwind input stylesheet
views/                  PHP pages and reusable page/PDF partials
vendor/                 Composer dependencies (generated locally)
```

## Privacy note

Resume text is extracted in the browser, then sent to the application server and to the configured AI provider for analysis. Saving an analysis stores the resume text and job description in the configured database so the report can be reopened later. Use test or sample documents when evaluating the project, and configure provider and database access accordingly.
