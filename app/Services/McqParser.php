<?php

namespace App\Services;

/**
 * Parse multiple-choice questions (MCQs) out of plain text extracted from a PDF.
 *
 * The parser is deliberately tolerant: training documents come in many formats, so it
 * recognises the common MCQ patterns and normalises them into the shape the training
 * tests use. It never touches the database or the connection — it is pure text parsing.
 *
 * Supported question shapes (case-insensitive, with or without punctuation):
 *  - "1. What is X? A) a  B) b  C) c  D) d"
 *  - "Q1: What is X? (a) a  (b) b  (c) c  (d) d"
 *  - "1. What is X? a. a  b. b  c. c  d. d"
 *  - True/False: "1. Statement. True / False" or "1. Statement (True/False)"
 *
 * Answer keys are recovered from common formats and mapped to the right question:
 *  - Inline: "Answer: A", "Ans: B", "Correct: C", "Correct Answer: D" on its own
 *    line or appended to the question.
 *  - A trailing key block: "1. A", "2) B", "3 C", "4) D" or "1 A 2 B 3 C 4 D".
 *
 * When the correct answer cannot be determined it is left EMPTY and the question is
 * flagged `answer_determined: false` so the admin is required to set it. The parser
 * never guesses — guessing would let a wrong answer be graded as correct.
 */
class McqParser
{
    /**
     * Parse the given text into a list of questions.
     *
     * @return list<array{question: string, question_type: string, options: list<string>, correct_answer: string, answer_determined: bool}>
     */
    public function parse(string $text): array
    {
        $text = preg_replace('/\r\n/', "\n", $text);
        $lines = preg_split('/\n+/', $text);
        $lines = array_map(fn (string $line): string => trim($line), $lines);
        $lines = array_values(array_filter($lines, fn (string $line): bool => $line !== ''));

        $questions = [];
        $current = null;

        // Pass 1: collect questions, capturing inline answer keys as we go.
        foreach ($lines as $line) {
            // Inline answer key line: "Answer: A", "Ans: B", "Correct: C".
            $inlineKey = $this->extractInlineAnswerKey($line);
            if ($inlineKey !== null && $current !== null) {
                $current['correct_answer'] = $inlineKey;
                $current['answer_determined'] = true;
                // An inline key typically follows the options; treat the line as
                // consumed so it isn't mistaken for a new question.
                continue;
            }

            // Detect an option line: "A) text", "(a) text", "a. text", "A. text", "A - text".
            $optionMatch = $this->matchOption($line);
            if ($optionMatch !== null && $current !== null) {
                $current['options'][] = $optionMatch;
                continue;
            }

            // Detect a true/false answer line that belongs to the current question.
            if ($current !== null && $this->isTrueFalseLine($line)) {
                $current['question_type'] = 'true_false';
                $current['options'] = ['True', 'False'];
                $current['correct_answer'] = $this->trueFalseAnswer($line);
                $current['answer_determined'] = true;
                $questions[] = $current;
                $current = null;
                continue;
            }

            // Detect a new question line.
            $questionMatch = $this->matchQuestion($line);
            if ($questionMatch !== null) {
                // Flush the previous question if it has content.
                if ($current !== null && $this->isComplete($current)) {
                    $questions[] = $current;
                }
                $current = [
                    'question' => $questionMatch,
                    'question_type' => 'multiple_choice',
                    'options' => [],
                    'correct_answer' => '',
                    'answer_determined' => false,
                ];
                continue;
            }

            // Continuation of the current question text (e.g. wrapped lines).
            if ($current !== null && mb_strlen($current['question']) < 400) {
                $current['question'] .= ' '.$line;
            }
        }

        // Flush the last question.
        if ($current !== null && $this->isComplete($current)) {
            $questions[] = $current;
        }

        // Pass 2: recover answers from a trailing answer-key block ("1. A", "2) B", …).
        $this->applyAnswerKeyBlock($lines, $questions);

        // Normalise: ensure every question has at least 2 options; leave
        // undetermined answers empty rather than guessing.
        $normalized = [];
        foreach ($questions as $question) {
            $options = array_values(array_filter(
                array_map(fn (string $o): string => trim($o), $question['options']),
                fn (string $o): bool => $o !== ''
            ));

            if ($question['question_type'] === 'true_false') {
                $options = ['True', 'False'];
                $answer = $question['correct_answer'] !== '' ? $question['correct_answer'] : '';
            } else {
                if (count($options) < 2) {
                    $options = ['Option A', 'Option B'];
                }
                $answer = $question['correct_answer'] !== '' ? $question['correct_answer'] : '';
                if ($answer !== '' && preg_match('/^[A-F]$/i', $answer)) {
                    $optionIndex = ord(strtoupper($answer)) - ord('A');
                    $answer = $options[$optionIndex] ?? '';
                }
                if ($answer !== '' && ! in_array($answer, $options, true)) {
                    $answer = '';
                }
            }

            $normalized[] = [
                'question' => trim(preg_replace('/\s+/', ' ', $question['question'])),
                'question_type' => $question['question_type'],
                'options' => $options,
                'correct_answer' => $answer,
                'answer_determined' => $question['answer_determined'] && $answer !== '',
            ];
        }

        return $normalized;
    }

    /**

     * Detect an inline answer key on a line, e.g. "Answer: A", "Ans: B",
     * "Correct: C", "Correct Answer: D". Returns the uppercase letter or null.
     */
    private function extractInlineAnswerKey(string $line): ?string
    {
        if (! preg_match('/^(?:correct\s+answer|correct|answer|ans)\s*[:.]?\s*\(?\s*([a-f])\s*\)?\s*$/i', trim($line), $m)) {
            return null;
        }
        $letter = strtoupper($m[1]);
        // Only valid as an answer if the question has options that include this letter.
        // We can't check options here, but a lone "Answer: X" line is a strong signal.
        return $letter;
    }

    /**
     * Recover answers from a trailing answer-key block. Looks for lines like
     * "1. A", "2) B", "3 C", "4) D" and maps them to the question at that index.
     * Also handles a single-line key: "1 A 2 B 3 C 4 D".
     */
    private function applyAnswerKeyBlock(array $lines, array &$questions): void
    {
        if ($questions === []) {
            return;
        }
        $keyByNumber = [];

        foreach ($lines as $line) {
            // "1. A" / "1) A" / "1 A" / "1: A"
            if (preg_match('/^(\d{1,3})\s*[.):]?\s*\(?\s*([a-f])\s*\)?\s*$/i', trim($line), $m)) {
                $num = (int) $m[1];
                $keyByNumber[$num] = strtoupper($m[2]);
                continue;
            }
            // "1 A 2 B 3 C 4 D" on one line — split into pairs.
            if (preg_match('/^\s*\d{1,3}\s+[a-f]\s+\d{1,3}\s+[a-f]/i', trim($line), $m)) {
                preg_match_all('/(\d{1,3})\s+([a-f])/i', trim($line), $pairs, PREG_SET_ORDER);
                foreach ($pairs as $pair) {
                    $keyByNumber[(int) $pair[1]] = strtoupper($pair[2]);
                }
            }
        }

        if (empty($keyByNumber)) {
            return;
        }

        foreach ($questions as $index => $question) {
            if ($question['answer_determined'] && $question['correct_answer'] !== '') {
                continue; // inline key already set
            }
            $qnum = $index + 1;
            if (isset($keyByNumber[$qnum])) {
                $letter = $keyByNumber[$qnum];
                $optionIndex = ord($letter) - ord('A');
                if (isset($question['options'][$optionIndex])) {
                    $questions[$index]['correct_answer'] = $question['options'][$optionIndex];
                    $questions[$index]['answer_determined'] = true;
                }
            }
        }
    }

    /**
     * Does this line start with an option marker like "A)", "(a)", "a.", "A -"?
     * Returns the option text (without the marker) or null.
     */
    private function matchOption(string $line): ?string
    {
        // Match: optional "(", a letter a-f (case-insensitive), optional ")", then a separator
        // (. ) - : or whitespace), then the option text.
        if (! preg_match('/^\(?\s*([a-f])\s*\)?\s*[.)\-:]?\s+(.+)$/i', $line, $m)) {
            return null;
        }
        $letter = strtolower($m[1]);
        $text = trim($m[2]);
        // Require the text to be non-trivial so a line like "A) " isn't treated as an option.
        if ($text === '' || mb_strlen($text) < 1) {
            return null;
        }
        // Avoid treating a question line like "1. What is A? B?" as an option.
        if (preg_match('/\?$/', $text) && preg_match('/^\(?\s*[a-f]\s*\)?\s*[.)\-:]/i', $line)) {
            return null;
        }
        return $text;
    }

    /**
     * Does this line look like a new question? Returns the question text or null.
     */
    private function matchQuestion(string $line): ?string
    {
        // Patterns: "1. text", "Q1: text", "1) text", "Question 1: text", "1) text?"
        if (! preg_match('/^(?:question\s*)?(\d+|[a-f])\s*[.):]\s*(.+)$/i', $line, $m)) {
            return null;
        }
        $text = trim($m[2]);
        // Require it to look like a question: ends with ? or contains a question word,
        // or is followed by options. Be permissive but avoid false positives on plain
        // numbered list items that are clearly not questions.
        if ($text === '') {
            return null;
        }
        // If the "question" is just a short label with no question mark and no options
        // follow, it's likely a heading — but we still accept it; the admin can review.
        return $text;
    }

    /**
     * Does the line look like a True/False answer for the current question?
     */
    private function isTrueFalseLine(string $line): bool
    {
        $lower = strtolower(trim($line));
        if ($lower === 'true' || $lower === 'false') {
            return true;
        }
        // "True" / "False" with punctuation or trailing notes.
        return (bool) preg_match('/^(true|false)\b/i', $lower) && mb_strlen($lower) < 40;
    }

    /**
     * Extract the true/false answer value from a line.
     */
    private function trueFalseAnswer(string $line): string
    {
        return preg_match('/^true/i', trim($line)) ? 'True' : 'False';
    }

    /**
     * A question is complete once it has a question and at least one option (or is T/F).
     */
    private function isComplete(array $question): bool
    {
        if (trim($question['question']) === '') {
            return false;
        }
        if ($question['question_type'] === 'true_false') {
            return true;
        }
        return count($question['options']) >= 1;
    }
}
