variable "region" {
  description = "AWS region containing the selected subnet."
  type        = string
}

variable "name" {
  description = "EC2 Name tag."
  type        = string
}

variable "instance_type" {
  description = "Approved EC2 instance type."
  type        = string
}

variable "image" {
  description = "Controlled operating-system image selection."
  type        = string
}

variable "subnet_id" {
  description = "Existing subnet in which to create the instance."
  type        = string
}

variable "security_group_id" {
  description = "Existing security group attached to the instance."
  type        = string
}

variable "key_name" {
  description = "Existing EC2 SSH key pair name."
  type        = string
}

variable "associate_public_ip" {
  description = "Explicitly opt in to a public IPv4 address."
  type        = bool
  default     = false
}

variable "root_volume_gb" {
  description = "Encrypted GP3 root volume size in GiB."
  type        = number
  default     = 32
}

variable "tags" {
  description = "Additional non-reserved resource tags."
  type        = map(string)
  default     = {}
}
