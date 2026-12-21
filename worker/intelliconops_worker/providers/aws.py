import os
import subprocess
import json as _json
import time
import shlex
import tempfile
from pathlib import Path
from contextlib import contextmanager
from collections.abc import Iterator
from typing import Any

from intelliconops_worker.models import Credentials, JobRequest
from intelliconops_worker.providers.base import CloudProvider
from intelliconops_worker.workflow_resources import ResourceLedger


class AwsProvider(CloudProvider):
    """AWS EC2 provisioning via CLI (boto3-free, uses aws CLI with --profile)."""

    def __init__(self, job: JobRequest):
        self.credentials = job.credentials
        self.region = job.vm.region or 'eu-west-2'
        self.profile = 'intelliconops'
        self.resource_ledger = ResourceLedger("aws")

    def _aws(self, *args: str, timeout: int = 120) -> subprocess.CompletedProcess:
        cmd = ['aws', '--region', self.region, '--profile', self.profile, '--no-cli-pager', *args]
        with aws_account_environment(self.credentials) as env:
            result = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, env=env)
        if result.returncode != 0:
            raise RuntimeError(f"aws {' '.join(args[:2])} failed: {result.stderr.strip() or f'exit code {result.returncode}'}")
        return result

    def _aws_json(self, *args: str, timeout: int = 120) -> dict:
        r = self._aws(*args, '--output', 'json', timeout=timeout)
        return _json.loads(r.stdout) if r.stdout.strip() else {}

    def execute(self, job: JobRequest) -> dict[str, Any]:
        if job.action == 'create':
            return self._create(job)
        if job.action == 'compensate':
            return self._compensate(job)

        instance_id = job.vm.external_id
        if not instance_id:
            instance_id = self._find_instance(job.vm.name)

        if job.action == 'start':
            self._aws('ec2', 'start-instances', '--instance-ids', instance_id, timeout=60)
            self._wait_state(instance_id, 'running')
        elif job.action == 'stop':
            self._aws('ec2', 'stop-instances', '--instance-ids', instance_id, timeout=60)
            self._wait_state(instance_id, 'stopped')
        elif job.action == 'restart':
            self._aws('ec2', 'reboot-instances', '--instance-ids', instance_id, timeout=60)
            self._wait_state(instance_id, 'running')
        elif job.action == 'delete':
            self._aws('ec2', 'terminate-instances', '--instance-ids', instance_id, timeout=60)
            return {'external_id': instance_id, 'status': 'deleted', 'provider': 'aws'}

        return self._state(job, instance_id)

    def _create(self, job: JobRequest) -> dict[str, Any]:
        network = job.vm.network or {}
        subnet_id = network.get('subnet_id')
        if not subnet_id:
            raise ValueError('AWS builds require a subnet ID.')

        name = job.vm.name
        instance_type = job.vm.size or 't4g.nano'
        # Always resolve AMI from SSM Parameter Store for the target region + architecture.
        # This avoids stale/region-mismatched AMI IDs and bracket-wrapping bugs.
        arch = 'arm64' if 't4g' in instance_type else 'amd64'
        ssm_path = f'/aws/service/canonical/ubuntu/server/24.04/stable/current/{arch}/hvm/ebs-gp3/ami-id'
        r = self._aws('ssm', 'get-parameter', '--name', ssm_path,
                      '--query', 'Parameter.Value', '--output', 'text', timeout=15)
        image_id = r.stdout.strip()
        if not image_id.startswith('ami-'):
            raise RuntimeError(f'SSM AMI resolution failed for {arch} in {self.region}: {r.stderr or r.stdout}')
        disk_gb = job.vm.os_disk_gb or 20
        public_ip = bool(network.get('public_ip'))

        # Get security group
        sg_result = self._aws('ec2', 'describe-security-groups',
            '--filters', 'Name=group-name,Values=intelliconops-workload-sg',
            '--query', 'SecurityGroups[0].GroupId',
            '--output', 'text', timeout=30)
        sg_id = sg_result.stdout.strip()
        if not sg_id or sg_id == 'None' or not sg_id.startswith('sg-'):
            raise RuntimeError(
                f'Security group "intelliconops-workload-sg" not found in {self.region}. '
                f'Ensure the VPC stack was deployed. Error: {sg_result.stderr.strip() or sg_id}'
            )

        # Build run-instances command
        cmd = [
            'ec2', 'run-instances',
            '--image-id', image_id,
            '--instance-type', instance_type,
            '--key-name', 'intelliconops-key',
            '--subnet-id', subnet_id,
            '--security-group-ids', sg_id,
            '--block-device-mappings', _json.dumps([{
                'DeviceName': '/dev/sda1',
                'Ebs': {
                    'VolumeSize': disk_gb,
                    'VolumeType': 'gp3',
                    'DeleteOnTermination': True,
                },
            }]),
            '--tag-specifications', _json.dumps([{
                'ResourceType': 'instance',
                'Tags': [
                    {'Key': 'Name', 'Value': name},
                    {'Key': 'ManagedBy', 'Value': 'IntelliconOps'},
                    {'Key': 'intelliconops:vm', 'Value': name},
                ],
            }]),
            '--query', 'Instances[0].InstanceId',
            '--output', 'text',
        ]

        if public_ip:
            cmd.insert(cmd.index('--security-group-ids') - 1, '--associate-public-ip-address')

        r = self._aws(*cmd, timeout=120)

        instance_id = r.stdout.strip()
        self.resource_ledger.record(
            'virtual_machine', name, instance_id, 'compute', 'created', True,
            {'instance_type': instance_type, 'ami': image_id, 'subnet': subnet_id},
        )

        # Wait for running state to get IPs
        self._wait_state(instance_id, 'running')
        return self._state(job, instance_id)

    def _state(self, job: JobRequest, instance_id: str | None = None) -> dict[str, Any]:
        iid = instance_id or job.vm.external_id or self._find_instance(job.vm.name)
        data = self._aws_json('ec2', 'describe-instances',
            '--instance-ids', iid,
            '--query', 'Reservations[0].Instances[0]',
            timeout=30)
        state = data.get('State', {}).get('Name', 'unknown')
        private_ip = data.get('PrivateIpAddress', '')
        public_ip_val = data.get('PublicIpAddress', '')

        return {
            'external_id': iid,
            'status': state,
            'private_ip': private_ip,
            'public_ip': public_ip_val or None,
            'provider': 'aws',
        }

    def _find_instance(self, name: str) -> str:
        r = self._aws('ec2', 'describe-instances',
            '--filters', f'Name=tag:Name,Values={name}',
            'Name=instance-state-name,Values=pending,running,stopping,stopped',
            '--query', 'Reservations[0].Instances[0].InstanceId',
            '--output', 'text', timeout=30)
        iid = r.stdout.strip()
        if not iid or iid == 'None':
            raise RuntimeError(f'EC2 instance {name!r} not found.')
        return iid

    def _wait_state(self, instance_id: str, target: str, timeout: int = 180) -> None:
        for _ in range(timeout // 5):
            data = self._aws_json('ec2', 'describe-instances',
                '--instance-ids', instance_id,
                '--query', 'Reservations[0].Instances[0].State.Name',
                timeout=15)
            state = data if isinstance(data, str) else ''
            if state == target:
                return
            if state == 'terminated' or state == 'shutting-down':
                raise RuntimeError(f'Instance {instance_id} entered {state} state while waiting for {target}.')
            time.sleep(5)
        raise TimeoutError(f'Instance {instance_id} did not reach {target!r} within {timeout}s.')

    def _compensate(self, job: JobRequest) -> dict[str, Any]:
        resources = job.compensate_resources or []
        deleted: list[str] = []
        for resource in resources:
            rtype = resource.get('resource_type', '')
            rid = resource.get('resource_id', '')
            name = resource.get('name', 'unknown')
            if rtype == 'virtual_machine' and rid:
                try:
                    self._aws('ec2', 'terminate-instances', '--instance-ids', rid, timeout=60)
                    deleted.append(f'{rtype}:{name}')
                    self.resource_ledger.record(rtype, name, rid, 'cleanup', 'deleted', True)
                except (RuntimeError, subprocess.TimeoutExpired) as exc:
                    self.resource_ledger.record(rtype, name, rid, 'cleanup', 'failed', False,
                                                {'error': str(exc)})
                    raise
        return {
            'status': 'compensated',
            'provider': 'aws',
            'deleted': deleted,
        }

    def vm_exists(self, name: str) -> bool:
        try:
            self._find_instance(name)
            return True
        except RuntimeError:
            return False

    def vm_sizes(self, location: str, zone: str | None = None) -> list[dict[str, Any]]:
        return _list_aws_instance_types(location, self.credentials)

def _aws_preflight(request) -> list[dict[str, Any]]:
    with aws_account_environment(request.credentials) as env:
        return _aws_preflight_with_environment(request, env)


def _aws_preflight_with_environment(request: Any, env: dict[str, str]) -> list[dict[str, Any]]:
    """Pre-build checks for AWS EC2 provisioning (control-plane API only)."""
    region = request.location or 'eu-west-2'
    profile = 'intelliconops'
    checks: list[dict[str, Any]] = []

    def aws(*args: str, timeout: int = 30) -> subprocess.CompletedProcess:
        return subprocess.run(
            ['aws', '--region', region, '--profile', profile, '--no-cli-pager', *args],
            capture_output=True, text=True, timeout=timeout, env=env,
        )

    # 1. Identity / credentials
    identity = aws('sts', 'get-caller-identity', '--output', 'json', timeout=30)
    if identity.returncode != 0:
        return [{
            'key': 'aws_identity', 'label': 'AWS identity', 'status': 'fail',
            'message': f'AWS credentials could not be resolved: {identity.stderr.strip()}',
            'details': {},
        }]
    checks.append({
        'key': 'aws_identity', 'label': 'AWS identity', 'status': 'pass',
        'message': f"AWS identity: {_json.loads(identity.stdout).get('Arn', 'unknown')}",
        'details': {},
    })

    # 2. Subnet exists
    subnet_id = request.subnet_id or ''
    if not subnet_id:
        checks.append({'key': 'aws_subnet', 'label': 'Subnet', 'status': 'fail',
                       'message': 'A subnet ID is required for AWS builds.', 'details': {}})
    else:
        r = aws('ec2', 'describe-subnets', '--subnet-ids', subnet_id,
                '--query', 'Subnets[0].SubnetId', '--output', 'text', timeout=30)
        if r.returncode != 0 or not r.stdout.strip().startswith('subnet-'):
            checks.append({'key': 'aws_subnet', 'label': 'Subnet', 'status': 'fail',
                           'message': f'Subnet {subnet_id} not found in {region}: {r.stderr.strip()}', 'details': {}})
        else:
            checks.append({'key': 'aws_subnet', 'label': 'Subnet', 'status': 'pass',
                           'message': f'Subnet {subnet_id} exists in {region}.', 'details': {}})

    # 3. Workload security group exists
    group_label = request.security_group_id or 'intelliconops-workload-sg'
    group_selector = (
        ('--group-ids', request.security_group_id)
        if request.security_group_id
        else ('--filters', 'Name=group-name,Values=intelliconops-workload-sg')
    )
    r = aws('ec2', 'describe-security-groups', *group_selector,
            '--query', 'SecurityGroups[0].GroupId', '--output', 'text', timeout=30)
    sg_id = r.stdout.strip()
    if r.returncode != 0 or not sg_id.startswith('sg-') or (
        request.security_group_id and sg_id != request.security_group_id
    ):
        checks.append({'key': 'aws_security_group', 'label': 'Security group', 'status': 'fail',
                       'message': f'Security group lookup failed: {r.stderr.strip() or f"{group_label} was not found."}', 'details': {}})
    else:
        checks.append({'key': 'aws_security_group', 'label': 'Security group', 'status': 'pass',
                       'message': f'Security group {sg_id} is available.', 'details': {}})

    # 4. SSH key pair exists
    key_name = request.key_name or 'intelliconops-key'
    r = aws('ec2', 'describe-key-pairs', '--key-names', key_name,
            '--query', 'KeyPairs[0].KeyName', '--output', 'text', timeout=30)
    if r.returncode != 0 or r.stdout.strip() != key_name:
        checks.append({'key': 'aws_key_pair', 'label': 'SSH key pair', 'status': 'fail',
                       'message': f'SSH key pair lookup failed: {r.stderr.strip() or f"{key_name} was not found."}', 'details': {}})
    else:
        checks.append({'key': 'aws_key_pair', 'label': 'SSH key pair', 'status': 'pass',
                       'message': f'SSH key pair "{key_name}" is available.', 'details': {}})

    # 5. Instance type exists
    itype = request.size or ''
    if not itype:
        checks.append({'key': 'aws_instance_type', 'label': 'Instance type', 'status': 'fail',
                       'message': 'An EC2 instance type is required.', 'details': {}})
    else:
        r = aws('ec2', 'describe-instance-types', '--instance-types', itype,
                '--query', 'InstanceTypes[0].InstanceType', '--output', 'text', timeout=30)
        if r.returncode != 0 or not r.stdout.strip():
            checks.append({'key': 'aws_instance_type', 'label': 'Instance type', 'status': 'fail',
                           'message': f'Instance type lookup failed: {r.stderr.strip() or f"{itype} is not available in {region}."}', 'details': {}})
        else:
            checks.append({'key': 'aws_instance_type', 'label': 'Instance type', 'status': 'pass',
                           'message': f'Instance type {itype} is available in {region}.', 'details': {}})

    # 6. AMI resolvable via SSM (matches the create path, which ignores the form's AMI field)
    if itype:
        arch = 'arm64' if 't4g' in itype else 'amd64'
        ssm_path = f'/aws/service/canonical/ubuntu/server/24.04/stable/current/{arch}/hvm/ebs-gp3/ami-id'
        r = aws('ssm', 'get-parameter', '--name', ssm_path,
                '--query', 'Parameter.Value', '--output', 'text', timeout=15)
        ami = r.stdout.strip()
        if r.returncode != 0 or not ami.startswith('ami-'):
            checks.append({'key': 'aws_ami', 'label': 'AMI', 'status': 'fail',
                           'message': f'Could not resolve the Ubuntu 24.04 {arch} AMI: {r.stderr.strip() or ami}', 'details': {}})
        else:
            checks.append({'key': 'aws_ami', 'label': 'AMI', 'status': 'pass',
                           'message': f'Resolved Ubuntu 24.04 {arch} AMI {ami}.', 'details': {}})

    return checks


def _list_aws_instance_types(location: str, credentials: Credentials) -> list[dict[str, Any]]:
    with aws_account_environment(credentials) as env:
        return _list_aws_instance_types_with_environment(location, env)


def _list_aws_instance_types_with_environment(location: str, env: dict[str, str]) -> list[dict[str, Any]]:
    """Standalone function — also used by the vm-sizes API endpoint."""
    import subprocess as _sp, json as _j
    candidate_types = ['t4g.nano', 't4g.micro', 't4g.small', 't3.nano', 't3.micro', 't3.small']
    cmd = [
        'aws', '--region', location, '--profile', 'intelliconops', '--no-cli-pager',
        'ec2', 'describe-instance-types',
        '--instance-types', *candidate_types,
        '--query', 'InstanceTypes[*].{name:InstanceType,vcpus:VCpuInfo.DefaultVCpus,memory_gb:MemoryInfo.SizeInMiB}',
        '--output', 'json',
    ]
    r = _sp.run(cmd, capture_output=True, text=True, timeout=30, env=env)
    if r.returncode != 0:
        raise RuntimeError(f"AWS instance type lookup failed: {r.stderr.strip() or r.stdout.strip()}")
    raw = _j.loads(r.stdout)
    sizes = []
    for t in raw:
        sizes.append({
            'name': t['name'],
            'vcpus': t.get('vcpus', 0),
            'memory_gb': round(t.get('memory_gb', 0) / 1024, 1),
        })
    return sizes


@contextmanager
def aws_account_environment(credentials: Credentials) -> Iterator[dict[str, str]]:
    if not (credentials.aws_role_arn and credentials.aws_trust_anchor_arn and credentials.aws_profile_arn):
        raise ValueError("AWS operations require the account's role, trust-anchor, and Roles Anywhere profile ARNs.")

    certificate = Path(os.getenv("AWS_ROLES_ANYWHERE_CERTIFICATE", "/workspace/aws/worker.pem"))
    private_key = Path(os.getenv("AWS_ROLES_ANYWHERE_PRIVATE_KEY", "/workspace/aws/worker.key"))
    signing_helper = Path(os.getenv("AWS_SIGNING_HELPER", "/usr/local/bin/aws_signing_helper"))
    missing = [str(path) for path in (certificate, private_key, signing_helper) if not path.is_file()]
    if missing:
        raise ValueError("AWS Roles Anywhere material is unavailable in the worker: " + ", ".join(missing))

    with tempfile.TemporaryDirectory(prefix="aws_discovery_") as directory:
        config = Path(directory) / "config"
        command = shlex.join([
            str(signing_helper), "credential-process",
            "--certificate", str(certificate), "--private-key", str(private_key),
            "--trust-anchor-arn", credentials.aws_trust_anchor_arn,
            "--profile-arn", credentials.aws_profile_arn,
            "--role-arn", credentials.aws_role_arn,
        ])
        config.write_text("[profile intelliconops]\ncredential_process = " + command + "\n", encoding="utf-8")
        config.chmod(0o600)
        env = {key: value for key, value in os.environ.items() if not key.startswith("AWS_")}
        env.update({
            "AWS_CONFIG_FILE": str(config),
            "AWS_SHARED_CREDENTIALS_FILE": "/dev/null",
            "AWS_EC2_METADATA_DISABLED": "true",
            "AWS_PAGER": "",
        })
        yield env


def _discover_aws(region: str, credentials: Credentials) -> dict[str, Any]:
    with aws_account_environment(credentials) as env:
        return _discover_aws_with_environment(region, env)


def _discover_aws_with_environment(region: str, env: dict[str, str]) -> dict[str, Any]:
    """Verify AWS credentials and discover EC2 instances in the target region.

    Uses an isolated account-specific CLI profile. Returns a dict compatible with
    the AzureProvider.discover() contract so the main endpoint can return
    a DiscoveryResponse uniformly.
    """
    import subprocess as _sp, json as _j

    # 1. Verify credentials via sts get-caller-identity
    id_result = _sp.run(
        ['aws', '--region', region, '--profile', 'intelliconops', '--no-cli-pager',
         'sts', 'get-caller-identity', '--output', 'json'],
        capture_output=True, text=True, timeout=15, env=env,
    )
    if id_result.returncode != 0:
        error_msg = id_result.stderr.strip() or 'Unknown AWS error'
        # Provide a more helpful message for common failures
        if 'could not be found' in error_msg.lower():
            error_msg = f"AWS profile 'intelliconops' not configured. Run 'aws configure --profile intelliconops'."
        elif 'expired' in error_msg.lower() or 'invalid' in error_msg.lower():
            error_msg = f"AWS credentials expired or invalid: {error_msg}"
        return {
            'ok': False,
            'resources': [],
            'resource_groups_scanned': 0,
            'total_discovered': 0,
            'error': error_msg,
        }

    identity = _j.loads(id_result.stdout)
    account_id = identity.get('Account', 'unknown')
    arn = identity.get('Arn', 'unknown')

    # 2. Discover EC2 instances
    discovered: list[dict[str, Any]] = []
    try:
        ec2_result = _sp.run(
            ['aws', '--region', region, '--profile', 'intelliconops', '--no-cli-pager',
             'ec2', 'describe-instances',
             '--query', 'Reservations[*].Instances[*].{InstanceId:InstanceId,Tags:Tags,State:State.Name,InstanceType:InstanceType,PrivateIpAddress:PrivateIpAddress,PublicIpAddress:PublicIpAddress,SubnetId:SubnetId,VpcId:VpcId,LaunchTime:LaunchTime}',
             '--output', 'json'],
            capture_output=True, text=True, timeout=30, env=env,
        )
        if ec2_result.returncode != 0:
            return {
                'ok': False,
                'resources': [],
                'resource_groups_scanned': 0,
                'total_discovered': 0,
                'error': ec2_result.stderr.strip() or 'EC2 inventory request failed.',
            }
        if ec2_result.stdout.strip():
            instances = _j.loads(ec2_result.stdout)
            # Flatten the nested list
            for reservation in instances:
                for instance in reservation if isinstance(reservation, list) else [reservation]:
                    if isinstance(instance, dict):
                        tags = {t['Key']: t['Value'] for t in (instance.get('Tags') or [])}
                        discovered.append({
                            'resource_type': 'virtual_machine',
                            'external_id': instance.get('InstanceId') or '',
                            'name': tags.get('Name') or instance.get('InstanceId') or '',
                            'resource_group': instance.get('VpcId') or '',
                            'region': region,
                            'status': instance.get('State', 'unknown'),
                            'size': instance.get('InstanceType') or '',
                            'image': None,
                            'os_disk_gb': None,
                            'private_ip': instance.get('PrivateIpAddress'),
                            'public_ip': instance.get('PublicIpAddress'),
                            'tags': tags,
                            'raw': None,
                        })
    except Exception as exc:
        return {
            'ok': False,
            'resources': [],
            'resource_groups_scanned': 0,
            'total_discovered': 0,
            'error': f'EC2 inventory request failed: {exc}',
        }

    return {
        'ok': True,
        'resources': discovered,
        'resource_groups_scanned': 1,
        'total_discovered': len(discovered),
        'account_id': account_id,
        'arn': arn,
    }
