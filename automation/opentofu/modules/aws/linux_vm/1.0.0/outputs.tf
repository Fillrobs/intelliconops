output "resource_id" {
  description = "EC2 instance ID."
  value       = aws_instance.linux_vm.id
}

output "resource_name" {
  description = "EC2 instance name."
  value       = var.name
}

output "private_ip" {
  description = "Private IPv4 address."
  value       = aws_instance.linux_vm.private_ip
}

output "public_ip" {
  description = "Public IPv4 address when explicitly enabled."
  value       = aws_instance.linux_vm.public_ip
}

output "hostname" {
  description = "Private DNS hostname assigned by EC2."
  value       = aws_instance.linux_vm.private_dns
}

output "network_id" {
  description = "Selected subnet ID."
  value       = aws_instance.linux_vm.subnet_id
}
