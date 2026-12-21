<?php

/*
 * Controlled Automation Knowledge ontology vocabulary (ADR 0001).
 *
 * This file is the versioned source of truth for allowed concept types,
 * key namespaces, relationship predicates, and source/target constraints.
 * Adding or changing a predicate requires an architecture review and a new
 * ontology version so retrieval traces and audit evidence can name the
 * vocabulary they used.
 */
return [
    'version' => '1.0.0',

    'origins' => [
        'manual' => 'Manually proposed by an ontology owner',
        'knowledge' => 'Derived from an approved knowledge source revision',
        'catalogue' => 'Deterministic projection from a platform catalogue',
    ],

    'concept_types' => [
        'knowledge_document' => ['namespace' => 'document', 'label' => 'Knowledge document'],
        'policy' => ['namespace' => 'policy', 'label' => 'Policy'],
        'standard' => ['namespace' => 'standard', 'label' => 'Standard'],
        'runbook' => ['namespace' => 'runbook', 'label' => 'Runbook'],
        'provider' => ['namespace' => 'provider', 'label' => 'Provider'],
        'operating_system' => ['namespace' => 'os', 'label' => 'Operating system'],
        'resource_type' => ['namespace' => 'resource-type', 'label' => 'Resource type'],
        'capability' => ['namespace' => 'capability', 'label' => 'Capability'],
        'action' => ['namespace' => 'action', 'label' => 'Action'],
        'blueprint' => ['namespace' => 'blueprint', 'label' => 'Blueprint'],
        'workflow_step_type' => ['namespace' => 'workflow-step', 'label' => 'Workflow step type'],
        'iac_module' => ['namespace' => 'iac-module', 'label' => 'IaC module'],
        'risk' => ['namespace' => 'risk', 'label' => 'Risk'],
        'control' => ['namespace' => 'control', 'label' => 'Control'],
        'validation_rule' => ['namespace' => 'validation-rule', 'label' => 'Validation rule'],
        'evidence_type' => ['namespace' => 'evidence-type', 'label' => 'Evidence type'],
        'failure_mode' => ['namespace' => 'failure-mode', 'label' => 'Failure mode'],
        'remediation' => ['namespace' => 'remediation', 'label' => 'Remediation'],
    ],

    /*
     * Allowed source/target concept types per controlled predicate. All
     * predicates are concept-to-concept in this vocabulary version; revision
     * and chunk level provenance (supersession, derivation, citation of a
     * specific revision) is carried by the provenance columns instead.
     */
    'predicates' => [
        'APPLIES_TO' => [
            'sources' => ['policy', 'standard', 'runbook'],
            'targets' => ['provider', 'operating_system', 'resource_type', 'blueprint', 'capability', 'iac_module'],
        ],
        'IMPLEMENTS' => [
            'sources' => ['iac_module', 'blueprint', 'action'],
            'targets' => ['capability'],
        ],
        'SUPPORTED_BY' => [
            'sources' => ['action', 'capability'],
            'targets' => ['provider'],
        ],
        'REQUIRES' => [
            'sources' => ['policy', 'standard', 'capability', 'action', 'blueprint', 'iac_module', 'workflow_step_type'],
            'targets' => ['control', 'capability', 'evidence_type'],
        ],
        'FORBIDS' => [
            'sources' => ['policy', 'standard'],
            'targets' => ['action', 'capability', 'risk'],
        ],
        'MITIGATES' => [
            'sources' => ['control', 'remediation'],
            'targets' => ['risk'],
        ],
        'VALIDATED_BY' => [
            'sources' => ['policy', 'standard', 'blueprint', 'workflow_step_type', 'iac_module'],
            'targets' => ['validation_rule'],
        ],
        'PRODUCES' => [
            'sources' => ['workflow_step_type', 'action', 'capability'],
            'targets' => ['evidence_type'],
        ],
        'CONSUMES' => [
            'sources' => ['workflow_step_type', 'action'],
            'targets' => ['resource_type', 'evidence_type'],
        ],
        'COMPATIBLE_WITH' => [
            'sources' => ['iac_module', 'blueprint', 'action'],
            'targets' => ['provider', 'operating_system'],
        ],
        'CONFLICTS_WITH' => [
            'sources' => ['policy', 'standard', 'capability', 'action'],
            'targets' => ['policy', 'standard', 'capability', 'action'],
        ],
        'SUPERSEDES' => [
            'sources' => ['policy', 'standard', 'runbook', 'blueprint', 'iac_module'],
            'targets' => ['policy', 'standard', 'runbook', 'blueprint', 'iac_module'],
        ],
        'DERIVED_FROM' => [
            'sources' => ['policy', 'standard', 'runbook', 'risk', 'control', 'remediation'],
            'targets' => ['knowledge_document'],
        ],
        'CITES' => [
            'sources' => ['policy', 'standard', 'runbook', 'knowledge_document'],
            'targets' => ['knowledge_document'],
        ],
        'MAY_REMEDIATE' => [
            'sources' => ['remediation', 'runbook'],
            'targets' => ['failure_mode'],
        ],
        'DEPENDS_ON' => [
            'sources' => ['blueprint', 'iac_module', 'capability'],
            'targets' => ['blueprint', 'iac_module', 'capability'],
        ],
    ],

    /*
     * Lint-only semantic constraints. These do not replace deterministic
     * execution policy; they identify structurally impossible or contradictory
     * published knowledge for review.
     */
    'lint' => [
        'acyclic_predicates' => ['SUPERSEDES', 'DEPENDS_ON'],
        'contradictory_predicate_pairs' => [
            ['REQUIRES', 'FORBIDS'],
        ],
    ],
];
