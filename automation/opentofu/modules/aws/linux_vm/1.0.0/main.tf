locals {
  architecture  = startswith(var.instance_type, "t4g.") ? "arm64" : "amd64"
  ami_parameter = "/aws/service/canonical/ubuntu/server/24.04/stable/current/${local.architecture}/hvm/ebs-gp3/ami-id"
}

data "aws_ssm_parameter" "ubuntu_ami" {
  name            = local.ami_parameter
  with_decryption = false
}

data "aws_subnet" "selected" {
  id = var.subnet_id
}

data "aws_security_group" "selected" {
  id = var.security_group_id
}

data "aws_key_pair" "selected" {
  key_name = var.key_name
}

resource "aws_instance" "linux_vm" {
  ami                         = data.aws_ssm_parameter.ubuntu_ami.insecure_value
  instance_type               = var.instance_type
  subnet_id                   = data.aws_subnet.selected.id
  vpc_security_group_ids      = [data.aws_security_group.selected.id]
  key_name                    = data.aws_key_pair.selected.key_name
  associate_public_ip_address = var.associate_public_ip

  metadata_options {
    http_endpoint               = "enabled"
    http_tokens                 = "required"
    http_put_response_hop_limit = 1
    instance_metadata_tags      = "disabled"
  }

  root_block_device {
    delete_on_termination = true
    encrypted             = true
    volume_size           = var.root_volume_gb
    volume_type           = "gp3"
  }

  tags = merge(var.tags, { Name = var.name })

  lifecycle {
    precondition {
      condition     = var.image == "ubuntu-24.04"
      error_message = "Only the controlled Ubuntu 24.04 image is supported."
    }
    precondition {
      condition     = data.aws_subnet.selected.vpc_id == data.aws_security_group.selected.vpc_id
      error_message = "The selected subnet and security group must belong to the same VPC."
    }
  }
}
