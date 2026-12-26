<?php

/**
 * Thin pass-through to the EmailFeedback domain class
 * (system/lib/ork3/class.EmailFeedback.php). No SQL and no business logic here.
 */
class Model_EmailFeedback extends Model
{
    public function receive(string $body): int
    {
        return Ork3::$Lib->emailfeedback->Receive($body);
    }

    /** 'bounce', 'complaint' or null. */
    public function problem(int $mundaneId): ?string
    {
        return Ork3::$Lib->emailfeedback->Problem($mundaneId);
    }

    public function lift(int $mundaneId): bool
    {
        return Ork3::$Lib->emailfeedback->Lift($mundaneId);
    }

    public function summary(): ?array
    {
        return Ork3::$Lib->emailfeedback->Summary();
    }
}
