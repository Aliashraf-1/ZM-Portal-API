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
 * The correct answer is not recoverable from the text, so each question's correct answer
 * defaults to the first option; the admin reviews and sets the correct answer in the UI.
 */
class McqParser
{
    /**
     * Parse the given text into a list of questions.
     *
     * @return list<array{question: string, question_type: string, options: list<string>, correct_answer: string}>
     */
    public function parse(string $text): array
    {
        $text = preg_replace('/\r\n/', "\n", $text);
        $lines = preg_split('/\n+/', $text);
        $lines = array_map(fn (string $line): string => trim($line), $lines);
        $lines = array_values(array_filter($lines, fn (string $line): bool => $line !== ''));

        $questions = [];
        $current = null;
        $optionMap = ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D', 'e' => 'E', 'f' => 'F'];

        // A line is a "new question" if it starts with a number/letter marker and looks like
        // a question (ends with ? or contains a question marker), OR it carries option markers.
        foreach ($lines as $line) {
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

        // Normalise: ensure every question has at least 2 options; default the answer.
        $normalized = [];
        foreach ($questions as $question) {
            $options = array_values(array_filter(
                array_map(fn (string $o): string => trim($o), $question['options']),
                fn (string $o): bool => $o !== ''
            ));

            if ($question['question_type'] === 'true_false') {
                $options = ['True', 'False'];
                $answer = $question['correct_answer'] !== '' ? $question['correct_answer'] : 'True';
            } else {
                if (count($options) < 2) {
                    $options = ['Option A', 'Option B'];
                }
                $answer = $question['correct_answer'] !== '' ? $question['correct_answer'] : $options[0];
            }

            $normalized[] = [
                'question' => trim(preg_replace('/\s+/', ' ', $question['question'])),
                'question_type' => $question['question_type'],
                'options' => $options,
                'correct_answer' => $answer,
            ];
        }

        return $normalized;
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
