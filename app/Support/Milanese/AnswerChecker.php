<?php

namespace App\Support\Milanese;

use Illuminate\Support\Str;

class AnswerChecker
{
    public const TYPES = ['translate_it', 'translate_mi', 'choice', 'cloze', 'order', 'pairs', 'write', 'boolean', 'error', 'dialogue', 'conjugation', 'flashcard'];

    public function normalize(string $value): string
    {
        $value = str_replace(['’', '‘', 'ʼ', '`', "\u{00a0}"], ["'", "'", "'", "'", ' '], $value);
        if (class_exists(\Normalizer::class)) {
            $value = \Normalizer::normalize($value, \Normalizer::FORM_C);
        }
        $value = preg_replace('/\s*\'\s*/u', "'", $value);

        return trim(preg_replace('/\s+/u', ' ', Str::lower($value)), " \t\n\r\0\x0B.!?…");
    }

    public function correct(array $exercise, mixed $answer): bool
    {
        if ($exercise['type'] === 'pairs') {
            if (! is_array($answer) || array_is_list($answer)) {
                return false;
            }
            ksort($answer);
            foreach ($exercise['answers'] as $accepted) {
                ksort($accepted);
                if ($accepted === $answer) {
                    return true;
                }
            }

            return false;
        }
        if ($exercise['type'] === 'order') {
            if (! is_array($answer) || ! array_is_list($answer)) {
                return false;
            }
            $answer = implode(' ', $answer);
        }
        if (! is_string($answer) && ! is_bool($answer)) {
            return false;
        }
        $answer = is_bool($answer) ? ($answer ? 'true' : 'false') : $answer;
        foreach ($exercise['answers'] as $accepted) {
            if ($this->normalize((string) $accepted) === $this->normalize($answer)) {
                return true;
            }
        }

        return false;
    }
}
