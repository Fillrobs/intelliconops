output "resource_id" {
  value = google_compute_instance.linux_vm.id
}
output "resource_name" {
  value = google_compute_instance.linux_vm.name
}
output "private_ip" {
  value = google_compute_instance.linux_vm.network_interface[0].network_ip
}
output "public_ip" {
  value = var.associate_public_ip ? google_compute_address.linux_vm[0].address : null
}
output "hostname" {
  value = google_compute_instance.linux_vm.hostname
}
output "network_id" {
  value = data.google_compute_subnetwork.selected.self_link
}
