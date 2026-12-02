<?php

namespace App\Policies;

/**
 * Arbeitszeitaufzeichnung: geführt wird sie von admin und büro. Wer mit
 * einem Mitarbeiter verknüpft ist, darf sein eigenes Monatsblatt
 * ansehen — das prüft der Controller am Mitarbeiter.
 */
class WorkDayPolicy extends MasterDataPolicy {}
