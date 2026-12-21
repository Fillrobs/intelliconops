<?php

namespace App\Enums;

enum GroupRole: string
{
    case Owner = 'vm_owner';
    case Member = 'vm_group_member';
    case Viewer = 'vm_viewer';
}
