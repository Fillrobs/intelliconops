variable "project_id" { type = string }
variable "region" { type = string }
variable "zone" { type = string }
variable "name" { type = string }
variable "machine_type" { type = string }
variable "image" { type = string }
variable "subnetwork" { type = string }
variable "service_account_email" { type = string }
variable "admin_username" { type = string }
variable "admin_ssh_public_key" {
  type      = string
  sensitive = true
}
variable "associate_public_ip" {
  type    = bool
  default = false
}
variable "root_volume_gb" {
  type    = number
  default = 20
}
variable "disk_encryption_key" {
  type      = string
  sensitive = true
}
variable "labels" {
  type    = map(string)
  default = {}
}
