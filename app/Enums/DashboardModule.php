<?php

namespace App\Enums;

/**
 * Product modules a dashboard widget depends on. A widget whose module is not
 * built yet is reported as "unavailable" (the apps show an honest empty
 * state); it never carries placeholder numbers.
 */
enum DashboardModule: string
{
    case Cases = 'cases';
    case Hearings = 'hearings';
    case Clients = 'clients';
    case Documents = 'documents';
    case Tasks = 'tasks';
    case Billing = 'billing';
    case CourtTracker = 'court_tracker';
    case LegalAi = 'legal_ai';
    case Messaging = 'messaging';
    // Phase 15: modules that dashboard widgets and quick actions can depend on.
    case Chambers = 'chambers';
    case Network = 'network';
    case Community = 'community';
}
