terraform {
  required_version = ">= 1.8.0"
}

variable "name" {
  type = string
}

output "name" {
  value = var.name
}
