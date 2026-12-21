output "resource_id" {
  value = azurerm_linux_virtual_machine.linux_vm.id
}
output "resource_name" {
  value = azurerm_linux_virtual_machine.linux_vm.name
}
output "private_ip" {
  value = azurerm_network_interface.linux_vm.private_ip_address
}
output "public_ip" {
  value = var.associate_public_ip ? azurerm_public_ip.linux_vm[0].ip_address : null
}
output "network_id" {
  value = data.azurerm_subnet.selected.id
}
