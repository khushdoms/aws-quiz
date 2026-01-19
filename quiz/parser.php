<?php
declare(strict_types=1);

/**
 * Parser for the "Incorrect_que_ans.py" text file.
 *
 * Supports TWO formats:
 * 1) New MCQ format (as in the provided file):
 *    - Question starts with: "Question #: <number>"
 *    - Question stem follows until options begin
 *    - Options are labeled lines: "A. ...", "B. ...", "C. ...", ...
 *    - Suggested answers line: "Suggested Answer: D" (may include emoji/text; may be multi like "A, C")
 *    - Questions separated by blank lines or "====" separators
 *
 * It extracts a list of questions, each with:
 * - question (string)
 * - options (array of ['text' => string, 'is_correct' => bool, 'explanation' => string])
 * - multi (bool) => true if multiple correct options
 * - title (e.g., "Question 1")
 * - overall_explanation (string)
 *
 * Heuristics:
 * - For legacy format: A new question starts at a line matching /^Question \d+/
 * - The question text is captured from the line(s) after the initial "Incorrect" marker
 *   up to the first blank line.
 * - Options are groups of lines followed by a line "Explanation".
 * - Correctness is determined by the most recent marker immediately before the option:
 *   "Correct answer", "Correct selection", or "Your selection is correct" => correct.
 *   "Your answer is incorrect" or "Your selection is incorrect" => incorrect.
 *   If no marker is present, the option defaults to incorrect.
 * - After "Explanation", lines are captured as the option explanation until we hit a new
 *   marker or the next question.
 * - "Overall explanation" for the question is captured when present.
 */
function parseIncorrectFile(string $filePath): array
{
    if (!is_file($filePath)) {
        return [];
    }
    $rawLines = file($filePath, FILE_IGNORE_NEW_LINES);
    if ($rawLines === false) {
        return [];
    }

    // Detect "new" format first
    $hasNewHeader = false;
    foreach ($rawLines as $ln) {
        if (preg_match('/^Question\s*#:\s*\d+\b/i', trim($ln))) {
            $hasNewHeader = true;
            break;
        }
    }
    if ($hasNewHeader) {
        return parseNewFormat($rawLines);
    }

    $questions = [];
    $q = null;
    $buffer = []; // collects potential option text until "Explanation"
    $currentOption = null;
    $lastMarker = null; // 'correct' | 'incorrect' | null
    $inQuestionText = false;
    $questionTextDone = false;
    $capturingExplanation = false;
    $capturingOverall = false;

    $flushOptionIfAny = function() use (&$q, &$buffer, &$currentOption, &$lastMarker) {
        if ($q === null) {
            $buffer = [];
            $currentOption = null;
            $lastMarker = null;
            return;
        }
        if (!empty($buffer)) {
            $text = trim(implode("\n", $buffer));
            if ($text !== '') {
                $opt = [
                    'text' => $text,
                    'is_correct' => ($lastMarker === 'correct'),
                    'explanation' => ''
                ];
                $q['options'][] = $opt;
                $currentOptionIndex = count($q['options']) - 1;
                $currentOption = &$q['options'][$currentOptionIndex];
            }
        }
        $buffer = [];
        // reset last marker after an option has consumed it
        $lastMarker = null;
    };

    $finishQuestionIfAny = function() use (&$q, &$questions) {
        if ($q !== null) {
            // finalize multi flag
            $numCorrect = 0;
            foreach ($q['options'] as $o) {
                if (!empty($o['is_correct'])) {
                    $numCorrect++;
                }
            }
            $q['multi'] = $numCorrect > 1;
            // trim strings
            $q['question'] = trim($q['question']);
            $q['overall_explanation'] = trim($q['overall_explanation']);
            $questions[] = $q;
        }
        $q = null;
    };

    $isMarker = function(string $line): ?string {
        $t = trim($line);
        if (preg_match('/^(Correct answer|Correct selection|Your selection is correct)\b/i', $t)) {
            return 'correct';
        }
        if (preg_match('/^(Your answer is incorrect|Your selection is incorrect)\b/i', $t)) {
            return 'incorrect';
        }
        if (preg_match('/^Overall explanation\b/i', $t)) {
            return 'overall';
        }
        if (preg_match('/^Explanation\b/i', $t)) {
            return 'explanation';
        }
        if (preg_match('/^Question\s+\d+\b/i', $t)) {
            return 'question';
        }
        return null;
    };

    for ($i = 0; $i < count($rawLines); $i++) {
        $line = $rawLines[$i];
        $trim = trim($line);

        $marker = $isMarker($line);
        if ($marker === 'question') {
            // finish previous question
            $finishQuestionIfAny();
            // start new question
            $q = [
                'title' => $trim,
                'question' => '',
                'options' => [],
                'multi' => false,
                'overall_explanation' => ''
            ];
            $inQuestionText = true;
            $questionTextDone = false;
            $capturingExplanation = false;
            $capturingOverall = false;
            $buffer = [];
            $currentOption = null;
            $lastMarker = null;
            continue;
        }
        if ($q === null) {
            continue; // ignore any headers before first question
        }

        if ($inQuestionText && !$questionTextDone) {
            // Skip a single "Incorrect" status line if present
            if ($trim === 'Incorrect') {
                continue;
            }
            // End question text at first blank line encountered after having some content
            if ($trim === '' && $q['question'] !== '') {
                $questionTextDone = true;
                $inQuestionText = false;
                continue;
            }
            if ($trim !== '') {
                $q['question'] .= ($q['question'] === '' ? '' : ' ') . rtrim($line);
            }
            continue;
        }

        // From here on, we are within the options/explanations area of a question
        if ($marker === 'overall') {
            // flush any pending option (without explanation)
            $flushOptionIfAny();
            $capturingOverall = true;
            $capturingExplanation = false;
            continue;
        }
        if ($marker === 'explanation') {
            // explanation for the most recently buffered option
            $flushOptionIfAny();
            $capturingExplanation = true;
            $capturingOverall = false;
            continue;
        }
        // Heuristic: Some options appear without explicit correctness markers.
        // If we are currently capturing an explanation and see a new line that
        // looks like the start of an option (imperative verb), treat it as a new option.
        if ($capturingExplanation && $marker === null && $trim !== '') {
            if (preg_match('/^(Configure|Implement|Use|Enable|Set up|Deploy|Utilize|Leverage|Establish|Create)\b/i', $trim)) {
                // End explanation, start a new option with default 'incorrect' unless set later
                $capturingExplanation = false;
                $capturingOverall = false;
                $lastMarker = 'incorrect';
                $buffer = [rtrim($line)];
                continue;
            }
        }
        if ($marker === 'correct' || $marker === 'incorrect') {
            // Start a new option; remember marker for the next buffered option
            $lastMarker = ($marker === 'correct') ? 'correct' : 'incorrect';
            $capturingExplanation = false;
            $capturingOverall = false;
            // Reset buffer to begin the option text that follows
            $buffer = [];
            continue;
        }

        // Collect contents according to current capture state
        if ($capturingOverall) {
            // finish when next question starts (handled at loop head)
            if ($trim !== '') {
                $q['overall_explanation'] .= ($q['overall_explanation'] === '' ? '' : "\n") . rtrim($line);
            }
            continue;
        }
        if ($capturingExplanation) {
            if ($currentOption !== null) {
                if ($trim !== '') {
                    $currentOption['explanation'] .= ($currentOption['explanation'] === '' ? '' : "\n") . rtrim($line);
                }
            }
            continue;
        }

        // Buffer potential option text; non-empty lines are considered part of option text
        if ($trim !== '') {
            $buffer[] = rtrim($line);
            continue;
        } else {
            // blank line between sections; keep it inside option text as separator
            if (!empty($buffer)) {
                $buffer[] = '';
            }
        }
    }

    // finalize last pending items
    if (!empty($buffer)) {
        // There was option text but no explicit Explanation; still create an option with no explanation
        $text = trim(implode("\n", $buffer));
        if ($text !== '' && $q !== null) {
            $q['options'][] = [
                'text' => $text,
                'is_correct' => ($lastMarker === 'correct'),
                'explanation' => ''
            ];
        }
    }
    $finishQuestionIfAny();

    return $questions;
}

/**
 * Parser for the "new" MCQ format:
 * - "Question #: N"
 * - Stem lines
 * - Options "A. ...", "B. ...", ...
 * - "Suggested Answer: X[, Y]"
 */
function parseNewFormat(array $rawLines): array
{
    $questions = [];

    $current = null;
    $mode = 'idle'; // idle|stem|options|explain
    $currentOptionLetter = null;
    $currentOptionText = '';
    $lettersToIndex = [];

    $flushOption = function() use (&$current, &$currentOptionLetter, &$currentOptionText, &$lettersToIndex) {
        if ($current === null) return;
        if ($currentOptionLetter === null) return;
        $text = trim($currentOptionText);
        // Always create option even if empty text (defensive)
        $current['options'][] = [
            'text' => $text,
            'is_correct' => false,
            'explanation' => ''
        ];
        $lettersToIndex[$currentOptionLetter] = count($current['options']) - 1;
        $currentOptionLetter = null;
        $currentOptionText = '';
    };

    $finishQuestion = function() use (&$current, &$questions, &$flushOption) {
        if ($current === null) return;
        $flushOption();
        // finalize multi flag
        $numCorrect = 0;
        foreach ($current['options'] as $opt) {
            if (!empty($opt['is_correct'])) $numCorrect++;
        }
        $current['multi'] = $numCorrect > 1;
        $current['question'] = trim($current['question']);
        $current['overall_explanation'] = trim($current['overall_explanation']);
        $questions[] = $current;
        $current = null;
    };

    for ($i = 0; $i < count($rawLines); $i++) {
        $line = $rawLines[$i];
        $trim = trim($line);

        // Separator lines - treat as soft boundaries
        if ($trim !== '' && preg_match('/^[=\-]{6,}$/', $trim)) {
            // finalize any current question
            $finishQuestion();
            $mode = 'idle';
            $lettersToIndex = [];
            continue;
        }

        // Start of question
        if (preg_match('/^Question\s*#:\s*(\d+)\b/i', $trim, $m)) {
            // finalize previous
            $finishQuestion();
            $current = [
                'title' => 'Question ' . $m[1],
                'question' => '',
                'options' => [],
                'multi' => false,
                'overall_explanation' => ''
            ];
            $mode = 'stem';
            $lettersToIndex = [];
            $currentOptionLetter = null;
            $currentOptionText = '';
            continue;
        }

        if ($current === null) {
            // ignore preface lines
            continue;
        }

        // Suggested Answer line
        if (preg_match('/^Suggested\s*Answer\s*:\s*(.+)$/i', $trim, $m)) {
            // Finish any pending option
            $flushOption();
            $right = strtoupper($m[1]);
            // extract letters A-Z possibly separated by commas/spaces/emoji
            preg_match_all('/[A-Z]/', $right, $mm);
            $letters = $mm[0] ?? [];
            $letters = array_values(array_unique($letters));
            foreach ($letters as $L) {
                if (isset($lettersToIndex[$L])) {
                    $idx = $lettersToIndex[$L];
                    $current['options'][$idx]['is_correct'] = true;
                }
            }
            // Enter explanation capture mode; collect any lines after Suggested Answer
            // (common pattern in the provided file uses lines starting with "=>")
            $mode = 'explain';
            continue;
        }

        // Explanation capture after Suggested Answer
        if ($mode === 'explain') {
            // Stop is handled by separator or new question at loop top
            // Keep explanatory content (strip leading "=> " if present)
            if ($trim === '') {
                // preserve paragraph breaks
                $current['overall_explanation'] .= ($current['overall_explanation'] === '' ? '' : "\n");
            } else {
                $lineText = rtrim($line);
                $lineText = preg_replace('/^\s*=>\s?/', '', $lineText);
                $current['overall_explanation'] .= ($current['overall_explanation'] === '' ? '' : "\n") . $lineText;
            }
            continue;
        }

        // Option lines "A. ..."
        if (preg_match('/^([A-Z])\.\s*(.*)$/', $line, $m)) {
            // Enter options mode
            if ($mode !== 'options') {
                $mode = 'options';
            }
            // flush previous option
            $flushOption();
            $currentOptionLetter = strtoupper($m[1]);
            $currentOptionText = $m[2] !== '' ? rtrim($m[2]) : '';
            continue;
        }

        // Accumulate based on mode
        if ($mode === 'stem') {
            // Append to question stem; keep paragraph structure
            if ($trim === '') {
                // preserve blank line as newline separator
                $current['question'] .= ($current['question'] === '' ? '' : "\n");
            } else {
                $current['question'] .= ($current['question'] === '' ? '' : "\n") . rtrim($line);
            }
            continue;
        }
        if ($mode === 'options') {
            // Continuation of option text until next option / suggested answer / question boundary
            if ($trim === '') {
                $currentOptionText .= "\n";
            } else {
                $currentOptionText .= ($currentOptionText === '' ? '' : "\n") . rtrim($line);
            }
            continue;
        }
    }

    // finalize at EOF
    if ($current !== null) {
        $finishQuestion();
    }

    return $questions;
}

/**
 * Build or load a cached questions JSON for performance.
 */
function loadQuestionsWithCache(string $sourcePath, string $cachePath): array
{
    $useCache = false;
    if (is_file($cachePath) && is_file($sourcePath)) {
        $cacheMTime = filemtime($cachePath);
        $srcMTime = filemtime($sourcePath);
        if ($cacheMTime !== false && $srcMTime !== false && $cacheMTime >= $srcMTime) {
            $useCache = true;
        }
    }
    if ($useCache) {
        $json = file_get_contents($cachePath);
        if ($json !== false) {
            $data = json_decode($json, true);
            if (is_array($data)) {
                return $data;
            }
        }
    }
    $questions = parseIncorrectFile($sourcePath);
    // Write cache directory if needed
    $dir = dirname($cachePath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($cachePath, json_encode($questions, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    return $questions;
}

