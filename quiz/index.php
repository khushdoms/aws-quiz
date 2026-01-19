<?php
declare(strict_types=1);
session_start();

require_once __DIR__ . '/parser.php';

$baseDir = dirname(__DIR__);
$candidates = ['Incorrect_que_ans.txt', 'Incorrect_que_ans.py'];
$sourcePath = '';
foreach ($candidates as $cand) {
	$p = $baseDir . DIRECTORY_SEPARATOR . $cand;
	if (is_file($p)) { $sourcePath = $p; break; }
}
if ($sourcePath === '') {
	// default to .txt path to avoid wiping cache if user renamed but file not yet present
	$sourcePath = $baseDir . DIRECTORY_SEPARATOR . 'Incorrect_que_ans.txt';
}
$cachePath  = __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'questions.json';
$questions  = loadQuestionsWithCache($sourcePath, $cachePath);

// Enforce content rules:
// - Each question must have at least 4 options
// - Multi-select questions (more than one correct) must have more than 4 options
$questions = array_values(array_filter($questions, function(array $q): bool {
    $optionCount = isset($q['options']) && is_array($q['options']) ? count($q['options']) : 0;
    $numCorrect = 0;
    if (!empty($q['options'])) {
        foreach ($q['options'] as $o) {
            if (!empty($o['is_correct'])) $numCorrect++;
        }
    }
    $isMulti = $numCorrect > 1;
    if ($optionCount < 4) return false;
    if ($isMulti && $optionCount <= 4) return false;
    return true;
}));

if (!isset($_SESSION['idx'])) {
    $_SESSION['idx'] = 0;
    $_SESSION['answers'] = []; // idx => ['selected' => array, 'correct' => bool]
	if (!isset($_SESSION['errors'])) {
		$_SESSION['errors'] = []; // idx => error message
	}
	if (!isset($_SESSION['window_start'])) {
		$_SESSION['window_start'] = null; // start index of current 10-question window
	}
	if (!isset($_SESSION['window_end'])) {
		$_SESSION['window_end'] = null; // end (exclusive) index of current 10-question window
	}
	if (!isset($_SESSION['chunk_size'])) {
		$_SESSION['chunk_size'] = 10; // default slot size
	}
	if (!isset($_SESSION['window_sequence'])) {
		$_SESSION['window_sequence'] = null; // for random selection: list of absolute indices
	}
	if (!isset($_SESSION['sequence_cursor'])) {
		$_SESSION['sequence_cursor'] = null; // position within window_sequence
	}
	if (!isset($_SESSION['random_meta'])) {
		$_SESSION['random_meta'] = null; // ['total'=>int, 'count'=>int]
	}
	if (!isset($_SESSION['mode'])) {
		$_SESSION['mode'] = null; // 'range' | 'random' | 'multi'
	}
}

$totalQuestions = count($questions);

// Helpers
function sanitizeArray(array $arr): array {
    $out = [];
    foreach ($arr as $v) {
        $out[] = is_numeric($v) ? (int)$v : 0;
    }
    return $out;
}

function evaluateAnswer(array $question, array $selectedIndices): array {
    $correctIndices = [];
    foreach ($question['options'] as $i => $opt) {
        if (!empty($opt['is_correct'])) {
            $correctIndices[] = $i;
        }
    }
    sort($correctIndices);
    $selected = array_values(array_unique($selectedIndices));
    sort($selected);
    $isCorrect = ($selected === $correctIndices);
    return [
        'is_correct' => $isCorrect,
        'correct_indices' => $correctIndices,
        'selected_indices' => $selected
    ];
}

// Render helpers
function renderQuestionHtml(string $text): string {
	// Normalize newlines
	$text = str_replace(["\r\n", "\r"], "\n", $text);
	$text = trim($text);
	if ($text === '') return '';
	// Split paragraphs on blank lines (two or more newlines)
	$parts = preg_split('/\n{2,}/', $text);
	if (!is_array($parts)) $parts = [$text];
	$out = '';
	foreach ($parts as $p) {
		$p = trim($p);
		if ($p === '') continue;
		// Preserve single line breaks within a paragraph
		$escaped = htmlspecialchars((string)$p);
		$escapedWithBreaks = nl2br($escaped, false); // renders \n as <br />
		// Normalize to <br> (without trailing slash) for consistency with rest of markup
		$escapedWithBreaks = str_replace('<br />', '<br>', $escapedWithBreaks);
		$out .= '<p class="q-para">' . $escapedWithBreaks . '</p>';
	}
	return $out;
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'restart') {
		// Retake within the same selected window
		$ws = $_SESSION['window_start'] ?? null;
		$we = $_SESSION['window_end'] ?? null;
		$_SESSION['answers'] = [];
		$_SESSION['errors'] = [];
		if ($ws !== null && $we !== null) {
			$_SESSION['idx'] = (int)$ws;
		} else {
			$_SESSION['idx'] = 0;
		}
	} elseif ($action === 'home') {
		// Go back to home (range selection)
		$_SESSION['idx'] = 0;
		$_SESSION['answers'] = [];
		$_SESSION['errors'] = [];
		$_SESSION['window_start'] = null;
		$_SESSION['window_end'] = null;
		$_SESSION['window_sequence'] = null;
		$_SESSION['sequence_cursor'] = null;
		$_SESSION['random_meta'] = null;
		$_SESSION['mode'] = null;
		header('Location: ' . $_SERVER['PHP_SELF']);
		exit;
	} elseif ($action === 'set_chunk') {
		$chunk = isset($_POST['chunk']) ? (int)$_POST['chunk'] : 10;
		if ($chunk <= 0) $chunk = 10;
		$_SESSION['chunk_size'] = $chunk;
		// reset selections
		$_SESSION['idx'] = 0;
		$_SESSION['answers'] = [];
		$_SESSION['errors'] = [];
		$_SESSION['window_start'] = null;
		$_SESSION['window_end'] = null;
		$_SESSION['window_sequence'] = null;
		$_SESSION['sequence_cursor'] = null;
		$_SESSION['random_meta'] = null;
		$_SESSION['mode'] = 'range';
		header('Location: ' . $_SERVER['PHP_SELF']);
		exit;
	} elseif ($action === 'select_range') {
		$start = isset($_POST['start']) ? max(0, (int)$_POST['start']) : 0;
		$slot = isset($_SESSION['chunk_size']) ? (int)$_SESSION['chunk_size'] : 10;
		if ($slot <= 0) $slot = 10;
		$end = min($start + $slot, $totalQuestions);
		if ($start >= $totalQuestions) {
			$start = 0;
			$end = min($slot, $totalQuestions);
		}
		$_SESSION['window_start'] = $start;
		$_SESSION['window_end'] = $end;
		$_SESSION['idx'] = $start;
		$_SESSION['answers'] = [];
		$_SESSION['errors'] = [];
		// clear random sequence if any
		$_SESSION['window_sequence'] = null;
		$_SESSION['sequence_cursor'] = null;
		$_SESSION['random_meta'] = null;
		$_SESSION['mode'] = 'range';
	} elseif ($action === 'random_select') {
		$total = isset($_POST['random_total']) ? (int)$_POST['random_total'] : 0;
		$count = isset($_POST['random_count']) ? (int)$_POST['random_count'] : 0;
		if ($total > $totalQuestions) $total = $totalQuestions;
		if ($total <= 0 || $count <= 0 || $count > $total) {
			$_SESSION['errors']['home'] = 'Enter valid numbers. Total >= Random count, both > 0, and within available questions.';
			header('Location: ' . $_SERVER['PHP_SELF']);
			exit;
		}
		$pool = range(0, $total - 1);
		shuffle($pool);
		$seq = array_slice($pool, 0, $count);
		$_SESSION['window_sequence'] = array_values($seq);
		$_SESSION['sequence_cursor'] = 0;
		$_SESSION['idx'] = $_SESSION['window_sequence'][0];
		$_SESSION['answers'] = [];
		$_SESSION['errors'] = [];
		$_SESSION['window_start'] = null;
		$_SESSION['window_end'] = null;
		$_SESSION['random_meta'] = ['total' => $total, 'count' => $count];
		$_SESSION['mode'] = 'random';
	} elseif ($action === 'start_multi') {
		// Build a sequence of all multi-select questions
		$seq = [];
		for ($i = 0; $i < $totalQuestions; $i++) {
			if (!empty($questions[$i]['multi'])) {
				$seq[] = $i;
			}
		}
		if (empty($seq)) {
			$_SESSION['errors']['home'] = 'No multi-select questions found.';
			header('Location: ' . $_SERVER['PHP_SELF']);
			exit;
		}
		$_SESSION['window_sequence'] = array_values($seq);
		$_SESSION['sequence_cursor'] = 0;
		$_SESSION['idx'] = $_SESSION['window_sequence'][0];
		$_SESSION['answers'] = [];
		$_SESSION['errors'] = [];
		$_SESSION['window_start'] = null;
		$_SESSION['window_end'] = null;
		$_SESSION['random_meta'] = ['total' => count($seq), 'count' => count($seq)];
		$_SESSION['mode'] = 'multi';
    }
    if ($action === 'submit') {
        $idx = (int)($_POST['idx'] ?? 0);
		$ws = $_SESSION['window_start'] ?? null;
		$we = $_SESSION['window_end'] ?? null;
		$seq = $_SESSION['window_sequence'] ?? null;
		$seqCur = $_SESSION['sequence_cursor'] ?? null;
		$allow = false;
		if (is_array($seq) && $seqCur !== null) {
			// allow only the active random question index
			if ($seqCur >= 0 && $seqCur < count($seq)) {
				$allow = ($idx === (int)$seq[$seqCur]);
			}
		} else {
			$upperBound = ($we !== null) ? (int)$we : $totalQuestions;
			$lowerBound = ($ws !== null) ? (int)$ws : 0;
			$allow = ($idx >= $lowerBound && $idx < $upperBound);
		}
		if ($allow) {
            // Only record if not answered yet
            if (!array_key_exists($idx, $_SESSION['answers'])) {
                $q = $questions[$idx];
                if (!empty($q['multi'])) {
                    $selected = isset($_POST['selected']) && is_array($_POST['selected']) ? sanitizeArray($_POST['selected']) : [];
                } else {
                    $sel = isset($_POST['selected']) ? (int)$_POST['selected'] : -1;
                    $selected = $sel >= 0 ? [$sel] : [];
                }
				// Require at least one selection
				if (empty($selected)) {
					$_SESSION['errors'][$idx] = 'Please choose at least one option before submitting.';
				} else {
					unset($_SESSION['errors'][$idx]);
					$eval = evaluateAnswer($q, $selected);
					$_SESSION['answers'][$idx] = [
						'selected' => $eval['selected_indices'],
						'correct' => $eval['is_correct'],
						'correct_indices' => $eval['correct_indices']
					];
				}
            }
        }
    } elseif ($action === 'next') {
        $idx = (int)($_POST['idx'] ?? 0);
		// clear any lingering error for this question
		if (isset($_SESSION['errors'][$idx])) {
			unset($_SESSION['errors'][$idx]);
		}
		$seq = $_SESSION['window_sequence'] ?? null;
		$seqCur = $_SESSION['sequence_cursor'] ?? null;
		if (is_array($seq) && $seqCur !== null) {
			$seqCur = (int)$seqCur + 1;
			$_SESSION['sequence_cursor'] = $seqCur;
			if ($seqCur >= count($seq)) {
				$_SESSION['idx'] = end($seq);
			} else {
				$_SESSION['idx'] = (int)$seq[$seqCur];
			}
		} else {
			$we = $_SESSION['window_end'] ?? null;
			$cap = ($we !== null) ? (int)$we : $totalQuestions;
			$_SESSION['idx'] = $idx + 1;
			if ($_SESSION['idx'] > $cap) {
				$_SESSION['idx'] = $cap;
			}
        }
    }
}

$idx = (int)($_SESSION['idx'] ?? 0);
$windowStart = $_SESSION['window_start'] ?? null;
$windowEnd = $_SESSION['window_end'] ?? null;
$sequence = $_SESSION['window_sequence'] ?? null;
$sequenceCursor = $_SESSION['sequence_cursor'] ?? null;
$randomMeta = $_SESSION['random_meta'] ?? null;
$inRandom = (is_array($sequence) && $sequenceCursor !== null);
$mode = $_SESSION['mode'] ?? null;
$hasWindow = ($windowStart !== null && $windowEnd !== null) || $inRandom;
$effectiveTotal = $inRandom
	? (is_array($sequence) ? count($sequence) : 0)
	: ($hasWindow ? max(0, (int)$windowEnd - (int)$windowStart) : $totalQuestions);

// Home page (range selection) if no window chosen
if (!$hasWindow) {
	// Build ranges of 10
	$slot = isset($_SESSION['chunk_size']) ? (int)$_SESSION['chunk_size'] : 10;
	if ($slot <= 0) $slot = 10;
	$ranges = [];
	for ($s = 0; $s < $totalQuestions; $s += $slot) {
		$e = min($s + $slot, $totalQuestions);
		$ranges[] = [$s, $e];
	}
	?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<title>Quiz - Choose Range</title>
	<link rel="stylesheet" href="style.css">
</head>
<body>
	<div class="container">
		<div class="header">
			<div><strong>Quiz</strong></div>
			<div></div>
			<div></div>
		</div>
		<h2>Choose a slot</h2>
		<div class="results">
			<div class="result-item"><strong>Total Questions:</strong> <?php echo (int)$totalQuestions; ?></div>
		</div>
		<form method="post" class="actions" style="margin-bottom:12px;">
			<label>Slot size:&nbsp;
				<input type="number" name="chunk" min="1" max="<?php echo (int)$totalQuestions; ?>" value="<?php echo (int)$slot; ?>" style="width:90px;">
			</label>
			<button type="submit" name="action" value="set_chunk" style="margin-left:8px;">Apply</button>
		</form>
		<div class="actions">
			<?php foreach ($ranges as [$s, $e]): 
				$labelStart = $s + 1;
				$labelEnd = $e;
			?>
				<form method="post" style="display:inline-block; margin: 6px 6px 0 0;">
					<input type="hidden" name="start" value="<?php echo (int)$s; ?>">
					<button type="submit" name="action" value="select_range"><?php echo (int)$labelStart; ?>-<?php echo (int)$labelEnd; ?></button>
				</form>
			<?php endforeach; ?>
		</div>
		<hr style="margin:18px 0;">
		<h3>Random Questions</h3>
		<p style="margin:0 0 8px;">Pick K random questions from the first T questions.</p>
		<?php if (!empty($_SESSION['errors']['home'])): ?>
			<div class="form-error" style="margin-bottom:8px;"><?php echo htmlspecialchars((string)$_SESSION['errors']['home']); unset($_SESSION['errors']['home']); ?></div>
		<?php endif; ?>
		<form method="post" class="actions" onsubmit="return (function(f){var t=f.random_total.value|0,c=f.random_count.value|0;if(t<=0||c<=0){alert('Values must be > 0');return false;}if(t><?php echo (int)$totalQuestions; ?>){alert('Total cannot exceed available questions');return false;}if(c>t){alert('Random count cannot exceed total');return false;}return true;})(this);">
			<label>Total (T):&nbsp;
				<input type="number" name="random_total" min="1" max="<?php echo (int)$totalQuestions; ?>" value="<?php echo (int)min($totalQuestions, max(10, $slot)); ?>" style="width:90px;">
			</label>
			<label style="margin-left:12px;">Random (K):&nbsp;
				<input type="number" name="random_count" min="1" max="<?php echo (int)$totalQuestions; ?>" value="10" style="width:90px;">
			</label>
			<button type="submit" name="action" value="random_select" style="margin-left:8px;">Start</button>
		</form>
		<hr style="margin:18px 0;">
		<h3>Multi-select Only</h3>
		<?php
			$multiCount = 0;
			for ($i = 0; $i < $totalQuestions; $i++) {
				if (!empty($questions[$i]['multi'])) $multiCount++;
			}
		?>
		<p style="margin:0 0 8px;">Start an exam containing only questions with multiple correct answers (<?php echo (int)$multiCount; ?> available).</p>
		<form method="post" class="actions">
			<button type="submit" name="action" value="start_multi" <?php echo $multiCount === 0 ? 'disabled' : ''; ?>>
				Start Multi-select Exam (<?php echo (int)$multiCount; ?>)
			</button>
		</form>
		</div>
	</div>
</body>
</html>
<?php
	exit;
}

// Results page
$finished = false;
if ($inRandom) {
	$finished = ($sequenceCursor !== null && is_array($sequence) && (int)$sequenceCursor >= count($sequence));
} else {
	$finished = ($idx >= $windowEnd);
}
if ($finished) {
	$correctCount = 0;
	if ($inRandom) {
		$totalWindow = is_array($sequence) ? count($sequence) : 0;
		if (is_array($sequence)) {
			foreach ($sequence as $absIdx) {
				if (array_key_exists($absIdx, $_SESSION['answers'])) {
					if (!empty($_SESSION['answers'][$absIdx]['correct'])) $correctCount++;
				}
			}
		}
	} else {
		$answeredCount = 0;
		for ($i = $windowStart; $i < $windowEnd; $i++) {
			if (array_key_exists($i, $_SESSION['answers'])) {
				$answeredCount++;
				if (!empty($_SESSION['answers'][$i]['correct'])) $correctCount++;
			}
		}
		$totalWindow = max(0, $windowEnd - $windowStart);
	}
	$wrongCount = max(0, $totalWindow - $correctCount); // treat unanswered as wrong
	$percent = $totalWindow > 0 ? round(($correctCount / $totalWindow) * 100, 2) : 0.0;
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Quiz Results</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="container">
        <div class="header">
            <div><strong>Quiz</strong></div>
			<div>
				<?php if ($mode === 'random' && $inRandom): ?>
					Random <?php echo (int)($randomMeta['count'] ?? $totalWindow); ?> from first <?php echo (int)($randomMeta['total'] ?? 0); ?>
				<?php elseif ($mode === 'multi' && $inRandom): ?>
					Multi-select only (<?php echo (int)$totalWindow; ?>)
				<?php else: ?>
					Questions <?php echo (int)($windowStart + 1); ?>-<?php echo (int)$windowEnd; ?>
				<?php endif; ?>
			</div>
            <form method="post">
                <button type="submit" name="action" value="restart">Retake Test</button>
				<button type="submit" name="action" value="home" style="margin-left:8px;">Home</button>
            </form>
        </div>
        <h2>Test Results</h2>
        <div class="results">
			<div class="result-item"><strong>Total Questions:</strong> <?php echo (int)$totalWindow; ?></div>
            <div class="result-item correct"><strong>Correct:</strong> <?php echo (int)$correctCount; ?></div>
			<div class="result-item wrong"><strong>Wrong:</strong> <?php echo (int)($totalWindow - $correctCount); ?></div>
            <div class="result-item percent"><strong>Percentage:</strong> <?php echo htmlspecialchars((string)$percent); ?>%</div>
        </div>
        <form method="post" class="actions">
			<button type="submit" name="action" value="restart">Restart</button>
			<button type="submit" name="action" value="home" style="margin-left:8px;">Home</button>
        </form>
    </div>
</body>
</html>
<?php
    exit;
}

// Guard against out-of-window index
if (!$inRandom) {
	if ($idx < $windowStart) {
		$idx = $windowStart;
		$_SESSION['idx'] = $idx;
	}
	if ($idx > $windowEnd) {
		$idx = $windowEnd;
		$_SESSION['idx'] = $idx;
	}
}

$q = ($idx >= 0 && $idx < $totalQuestions) ? $questions[$idx] : null;
if ($q === null) {
    echo 'No questions found.';
    exit;
}
$answered = array_key_exists($idx, $_SESSION['answers']);
$answerData = $answered ? $_SESSION['answers'][$idx] : null;
$serverError = $_SESSION['errors'][$idx] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Quiz</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="container">
        <div class="header">
            <div><strong><?php echo htmlspecialchars($q['title']); ?></strong></div>
			<div>
				<?php if ($inRandom): ?>
					Question <?php echo (int)(($sequenceCursor ?? 0) + 1); ?> of <?php echo (int)$effectiveTotal; ?>
				<?php else: ?>
					Question <?php echo (int)($idx - $windowStart + 1); ?> of <?php echo (int)max(0, $windowEnd - $windowStart); ?>
				<?php endif; ?>
			</div>
            <form method="post">
                <button type="submit" name="action" value="restart">Retake Test</button>
				<button type="submit" name="action" value="home" style="margin-left:8px;">Home</button>
            </form>
        </div>
        <div class="question">
			<?php echo renderQuestionHtml($q['question']); ?>
        </div>
		<form method="post" class="options" id="quiz-form">
            <input type="hidden" name="idx" value="<?php echo (int)$idx; ?>">
			<?php
			$numCorrect = 0;
			foreach ($q['options'] as $o) {
				if (!empty($o['is_correct'])) $numCorrect++;
			}
			if ($numCorrect > 1): ?>
				<div class="notice">Select exactly <?php echo (int)$numCorrect; ?> option<?php echo $numCorrect > 1 ? 's' : ''; ?>.</div>
			<?php endif; ?>
			<?php if (!$answered): ?>
				<div id="client-error" class="form-error" style="<?php echo $serverError ? '' : 'display:none;'; ?>">
					<?php echo htmlspecialchars($serverError ?: ''); ?>
				</div>
			<?php endif; ?>
            <ul>
                <?php foreach ($q['options'] as $i => $opt): 
                    $inputName = 'selected' . (!empty($q['multi']) ? '[]' : '');
                    $checked = '';
                    if ($answered) {
                        $checked = in_array($i, $answerData['selected'] ?? [], true) ? 'checked' : '';
                    }
                ?>
                    <li class="option">
                        <label>
                            <?php if (!empty($q['multi'])): ?>
                                <input type="checkbox" name="selected[]" value="<?php echo (int)$i; ?>" <?php echo $checked; ?> <?php echo $answered ? 'disabled' : ''; ?>>
                            <?php else: ?>
                                <input type="radio" name="selected" value="<?php echo (int)$i; ?>" <?php echo $checked; ?> <?php echo $answered ? 'disabled' : ''; ?>>
                            <?php endif; ?>
                            <span class="opt-text"><?php echo nl2br(htmlspecialchars($opt['text'])); ?></span>
                        </label>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="actions">
                <?php if (!$answered): ?>
                    <button type="submit" name="action" value="submit">Submit</button>
                <?php else: ?>
					<?php if ($inRandom ? ((($sequenceCursor ?? 0) + 1) < $effectiveTotal) : ($idx + 1 < $windowEnd)): ?>
                        <button type="submit" name="action" value="next">Next</button>
                    <?php else: ?>
                        <button type="submit" name="action" value="next">Finish</button>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </form>
		<script>
		(function(){
			var form = document.getElementById('quiz-form');
			if (!form) return;
			form.addEventListener('submit', function(e){
				var action = (e.submitter && e.submitter.name === 'action') ? e.submitter.value : '';
				if (action !== 'submit') return;
				var inputs = form.querySelectorAll('input[type="radio"], input[type=\"checkbox\"]');
				var anyChecked = false;
				for (var i=0;i<inputs.length;i++){ if (!inputs[i].disabled && inputs[i].checked){ anyChecked = true; break; } }
				if (!anyChecked){
					e.preventDefault();
					var err = document.getElementById('client-error');
					if (err){
						err.style.display = '';
						err.textContent = 'Please choose at least one option before submitting.';
					} else {
						alert('Please choose at least one option before submitting.');
					}
				}
			});
		})();
		</script>

        <?php if ($answered): 
            $isCorrect = !empty($answerData['correct']);
            $correctIdxs = $answerData['correct_indices'] ?? [];
        ?>
            <div class="feedback <?php echo $isCorrect ? 'ok' : 'err'; ?>">
                <?php if ($isCorrect): ?>
                    <strong>Great! Correct answer.</strong>
                <?php else: ?>
                    <strong>Incorrect.</strong> The correct solution is shown below.
                <?php endif; ?>
            </div>
            <div class="solution">
                <h3>Correct Solution<?php echo count($correctIdxs) > 1 ? 's' : ''; ?></h3>
                <?php foreach ($correctIdxs as $ci): 
                    $opt = $q['options'][$ci];
                ?>
                    <div class="solution-item">
                        <div class="solution-text"><?php echo nl2br(htmlspecialchars($opt['text'])); ?></div>
                        <?php if (!empty($opt['explanation'])): ?>
                            <div class="solution-expl">
                                <em>Explanation:</em><br>
                                <?php echo nl2br(htmlspecialchars($opt['explanation'])); ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php if (!empty($q['overall_explanation'])): ?>
                    <div class="overall-expl">
                        <strong>Overall:</strong><br>
                        <?php echo (htmlspecialchars($q['overall_explanation'])); ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>

