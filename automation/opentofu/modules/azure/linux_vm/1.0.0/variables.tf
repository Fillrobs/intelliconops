variable "region" { type = string }
variable "resource_group_name" { type = string }
variable "name" { type = string }
variable "size" { type = string }
variable "image" { type = string }
variable "subnet_id" { type = string }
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
  default = 32
}
variable "tags" {
  type    = map(string)
  default = {}
}
