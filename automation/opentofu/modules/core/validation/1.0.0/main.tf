terraform {
  required_version = ">= 1.10.0, < 2.0.0"
}

# Phase 3 intentionally validates the controlled execution path without
# declaring or changing cloud resources. Provider modules arrive in Phase 4.
