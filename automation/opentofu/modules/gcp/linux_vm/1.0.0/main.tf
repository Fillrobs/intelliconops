locals {
  subnetwork_name = reverse(split("/", trim(var.subnetwork, "/")))[0]
  managed_labels = {
    managed-by                   = "intelliconops"
    intelliconops-module         = "gcp-linux-vm"
    intelliconops-module-version = "1-0-0"
  }
}

data "google_compute_image" "ubuntu" {
  family  = "ubuntu-2404-lts-amd64"
  project = "ubuntu-os-cloud"
}

data "google_compute_subnetwork" "selected" {
  name    = local.subnetwork_name
  region  = var.region
  project = var.project_id
}

resource "google_compute_address" "linux_vm" {
  count        = var.associate_public_ip ? 1 : 0
  name         = "${var.name}-ipv4"
  project      = var.project_id
  region       = var.region
  address_type = "EXTERNAL"
  network_tier = "PREMIUM"
}

# trivy:ignore:GCP-0033 -- The required disk_encryption_key variable supplies a customer-managed Cloud KMS key.
resource "google_compute_instance" "linux_vm" {
  name                      = var.name
  project                   = var.project_id
  zone                      = var.zone
  machine_type              = var.machine_type
  allow_stopping_for_update = true
  deletion_protection       = false
  labels                    = merge(var.labels, local.managed_labels)

  boot_disk {
    auto_delete = true
    # trivy:ignore:GCP-0033 -- Trivy cannot resolve the customer-managed key supplied by variable at plan time.
    initialize_params {
      image  = data.google_compute_image.ubuntu.self_link
      size   = var.root_volume_gb
      type   = "pd-balanced"
      labels = merge(var.labels, local.managed_labels)
    }

    disk_encryption_key {
      kms_key_self_link = var.disk_encryption_key
    }
  }

  network_interface {
    subnetwork = data.google_compute_subnetwork.selected.self_link

    dynamic "access_config" {
      for_each = var.associate_public_ip ? [1] : []
      content {
        nat_ip       = google_compute_address.linux_vm[0].address
        network_tier = "PREMIUM"
      }
    }
  }

  metadata = {
    block-project-ssh-keys = "true"
    enable-oslogin         = "TRUE"
  }

  shielded_instance_config {
    enable_secure_boot          = true
    enable_vtpm                 = true
    enable_integrity_monitoring = true
  }

  service_account {
    email  = var.service_account_email
    scopes = ["https://www.googleapis.com/auth/cloud-platform"]
  }

  lifecycle {
    precondition {
      condition     = var.image == "ubuntu-24.04"
      error_message = "Only the controlled Ubuntu 24.04 image is supported."
    }
    precondition {
      condition     = startswith(var.zone, "${var.region}-")
      error_message = "The selected zone must belong to the requested GCP region."
    }
  }
}
