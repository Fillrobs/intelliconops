locals {
  subnet_segments = split("/", trim(var.subnet_id, "/"))
  managed_tags = {
    managed-by                   = "intelliconops"
    intelliconops-module         = "azure/linux_vm"
    intelliconops-module-version = "1.0.0"
  }
}

data "azurerm_resource_group" "selected" {
  name = var.resource_group_name
}

data "azurerm_subnet" "selected" {
  name                 = local.subnet_segments[9]
  virtual_network_name = local.subnet_segments[7]
  resource_group_name  = local.subnet_segments[3]
}

data "azurerm_virtual_network" "selected" {
  name                = local.subnet_segments[7]
  resource_group_name = local.subnet_segments[3]
}

resource "azurerm_public_ip" "linux_vm" {
  count               = var.associate_public_ip ? 1 : 0
  name                = "${var.name}-pip"
  location            = var.region
  resource_group_name = data.azurerm_resource_group.selected.name
  allocation_method   = "Static"
  sku                 = "Standard"
  tags                = merge(var.tags, local.managed_tags)
}

resource "azurerm_network_interface" "linux_vm" {
  name                = "${var.name}-nic"
  location            = var.region
  resource_group_name = data.azurerm_resource_group.selected.name
  tags                = merge(var.tags, local.managed_tags)

  ip_configuration {
    name                          = "primary"
    subnet_id                     = data.azurerm_subnet.selected.id
    private_ip_address_allocation = "Dynamic"
    public_ip_address_id          = var.associate_public_ip ? azurerm_public_ip.linux_vm[0].id : null
  }
}

resource "azurerm_network_interface_security_group_association" "linux_vm" {
  network_interface_id      = azurerm_network_interface.linux_vm.id
  network_security_group_id = data.azurerm_subnet.selected.network_security_group_id

  lifecycle {
    precondition {
      condition     = data.azurerm_subnet.selected.network_security_group_id != null && data.azurerm_subnet.selected.network_security_group_id != ""
      error_message = "The selected Azure subnet must have a network security group."
    }
  }
}

resource "azurerm_linux_virtual_machine" "linux_vm" {
  name                            = var.name
  computer_name                   = var.name
  location                        = var.region
  resource_group_name             = data.azurerm_resource_group.selected.name
  size                            = var.size
  admin_username                  = var.admin_username
  disable_password_authentication = true
  network_interface_ids           = [azurerm_network_interface.linux_vm.id]
  tags                            = merge(var.tags, local.managed_tags, { Name = var.name })

  admin_ssh_key {
    username   = var.admin_username
    public_key = var.admin_ssh_public_key
  }

  os_disk {
    name                 = "${var.name}-osdisk"
    caching              = "ReadWrite"
    storage_account_type = "StandardSSD_LRS"
    disk_size_gb         = var.root_volume_gb
  }

  source_image_reference {
    publisher = "Canonical"
    offer     = "ubuntu-24_04-lts"
    sku       = "server"
    version   = "latest"
  }

  lifecycle {
    # Platform key rotation is performed in place through Azure's VM agent.
    # Replacing a running VM solely because that operational key changed would
    # be destructive and is outside this module's governed lifecycle.
    ignore_changes = [admin_ssh_key]

    precondition {
      condition     = var.image == "ubuntu-24.04"
      error_message = "Only the controlled Ubuntu 24.04 image is supported."
    }
    precondition {
      condition     = lower(data.azurerm_virtual_network.selected.location) == var.region
      error_message = "The selected subnet virtual network must be in the requested Azure region."
    }
  }
}
