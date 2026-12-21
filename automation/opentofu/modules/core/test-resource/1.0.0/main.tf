terraform {
  required_version = ">= 1.10.0, < 2.0.0"
}

resource "terraform_data" "phase5_acceptance" {
  input = "IntelliconOps Phase 5"
}

output "resource_id" {
  description = "Identifier used to verify sanitized output capture."
  value       = terraform_data.phase5_acceptance.id
}
