<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesHookOnHiddenEnumCase\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesHookOnHiddenEnumCase\Models\Envelope;

final class EnvelopeController
{
    #[Query]
    public function envelope(): Envelope
    {
        return Envelope::Open;
    }
}
