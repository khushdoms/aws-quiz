## AWS Data Engineer Quiz - Setup and Usage

### Overview
This is a lightweight PHP quiz app that parses a text file of multiple‑choice questions and lets you practice in slots or as a random subset.

- Source file: `Incorrect_que_ans.txt` (or `Incorrect_que_ans.py`) in the project root
- App: `quiz/index.php`
- Parser and cache:
  - `quiz/parser.php`
  - `quiz/cache/questions.json` (auto‑generated)

### Requirements
- PHP 8+ (CLI or Apache/Nginx with PHP)
- No database required

### Quick Start
1) Place your question source file at the project root as `Incorrect_que_ans.txt`.

2) Start a local PHP server (fastest way):

```bash
cd path/to/aws_de
php -S localhost:8000 -t quiz
```

3) Open the app:

- Go to `http://localhost:8000/` in your browser.

Or with Apache/Nginx:

- Point your web server’s DocumentRoot to the `quiz/` folder (or serve it as a sub‑path).

### Loading and Using the Exam
- On the home screen:
  - Set a “Slot size” to split the exam into flexible ranges (e.g., 20 → 1–20, 21–40, …).
  - Click a range button to start that block.
  - Or use “Random Questions”:
    - Total (T): first T questions to sample from
    - Random (K): how many to pick (must be ≤ T)
    - The app enforces: K > 0, T > 0, and K ≤ T ≤ total available

- During the quiz:
  - Submit an answer, then use Next/Finish to proceed.
  - The results screen shows your score and lets you Retake or go Home.

### Supported File Format (new MCQ format)
- Question header:

```
Question #: 1
```

- Options start with capital letters and a dot:

```
A. First option
B. Second option
C. Third option
D. Fourth option
```

- Suggested answer line (single or multiple letters allowed):

```
Suggested Answer: B
```

or multi‑select, e.g.:

```
Suggested Answer: AD
```

Notes:
- Extra separators like `====` lines are OK (the parser treats them as boundaries).
- The parser pulls only the letters from the “Suggested Answer” line, so `A, D` or `A D` also work.

### Updating the Exam
- Replace or edit `Incorrect_que_ans.txt`.
- If changes don’t appear, delete the cache file so it rebuilds on next load:
  - `quiz/cache/questions.json`

### Folder Structure (key files)
- `Incorrect_que_ans.txt`  ← your source exam file (root)
- `quiz/index.php`         ← main UI and session flow
- `quiz/parser.php`        ← file parser (new/legacy formats)
- `quiz/cache/questions.json` ← auto‑generated cache
- `quiz/style.css`         ← basic styles

### Troubleshooting
- “No questions found.”
  - Ensure `Incorrect_que_ans.txt` exists in the project root and uses the supported format.
- Changes not visible after editing the source file:
  - Remove `quiz/cache/questions.json` to force re‑parse.
- PHP not found:
  - Install PHP and make sure it’s on your system PATH (Windows/Mac/Linux).

