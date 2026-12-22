<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums;

/**
 * Who receives a human task after the applicant resubmits (ADR-064).
 */
enum ResubmissionAssignment: string
{
    case PreviousAssignee = 'previous_assignee';
    case NodeAssignment = 'node_assignment';
    case SpecificAssignee = 'specific_assignee';
}
