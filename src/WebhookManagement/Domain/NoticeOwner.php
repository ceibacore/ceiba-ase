<?php

declare(strict_types=1);

namespace CeibaAse\WebhookManagement\Domain;

/** Whose sale a verified notice is about. */
enum NoticeOwner
{
    /** The sale is in this database, whatever its tag says. */
    case Known;
    /** Tagged as ours, but the sale is not here: a failure worth a retry. */
    case Claimed;
    /** Tagged by another application on the same account. */
    case Foreign;
    /** Nothing says whose it is. */
    case Unknown;
}
