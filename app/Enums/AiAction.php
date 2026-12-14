<?php

namespace App\Enums;

/** Prepared assistant tasks (Phase 10); each belongs to one conversation kind. */
enum AiAction: string
{
    case ExplainLaw = 'explain_law';
    case CaseSummary = 'case_summary';
    case CourtQuestions = 'court_questions';
    case CasePreparation = 'case_preparation';
    case DocumentSummary = 'document_summary';
    case DocumentAnalysis = 'document_analysis';

    public function kind(): AiConversationKind
    {
        return match ($this) {
            self::ExplainLaw => AiConversationKind::General,
            self::CaseSummary, self::CourtQuestions, self::CasePreparation => AiConversationKind::Case,
            self::DocumentSummary, self::DocumentAnalysis => AiConversationKind::Document,
        };
    }

    /** Summaries and analyses read the whole (beginning of the) document instead of searched passages. */
    public function readsWholeDocument(): bool
    {
        return $this === self::DocumentSummary || $this === self::DocumentAnalysis;
    }
}
