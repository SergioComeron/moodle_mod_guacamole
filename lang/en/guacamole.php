<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * English strings for guacamole
 *
 * You can have a rather longer description of the file as well,
 * if you like, and it can span multiple lines.
 *
 * @package    mod_guacamole
 * @copyright  2019 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['access'] = 'Access';
$string['active'] = 'Active';
$string['addnewimage'] = 'Add a new image';
$string['allow'] = 'Start of lab';
$string['availableinstances'] = 'Available instances';
$string['calendarstart'] = 'The lab \'{$a}\' start';
$string['clicktoopen'] = 'Click {$a} to access laboratory.';
$string['createandstart'] = 'Create and start the virtual machine';
$string['createnewdeleting'] = 'Create new machine by deleting previous one';
$string['crontask'] = 'Stop labs';
$string['crontaskdelete'] = 'Delete labs';
$string['datecreation'] = 'Date creation';
$string['datetodelete'] = 'Date to delete';
$string['daystodelete'] = 'Days to delete';
$string['debug'] = 'Debug';
$string['debugex'] = 'Show errors when launching lab';
$string['defaultdaystodelete'] = "Default days to delete";
$string['defaulttimetoshutdown'] = 'Default number of minutes to shutdown';
$string['deletecomputerconfirm'] = 'Are you sure you want to delete this computer?';
$string['deleteimageconfirm'] = 'Are you sure you want to delete this image?';
$string['deletingscheduled'] = 'The machine has been marked for deletion and will be removed shortly.';
$string['domainserver'] = 'Guacamole domain server';
$string['domainserverex'] = 'Server domain of guacamole backend';
$string['editaimage'] = 'Edit a image';
$string['freeslotsavailable'] = 'Free lab slots: {$a->available} of {$a->max}';
$string['gcpdisktype'] = 'GCP disk type';
$string['gcpdisktypeex'] = 'Google Cloud persistent disk type (e.g. pd-ssd, pd-balanced, pd-standard)';
$string['gcperror'] = 'Google Cloud error: {$a}';
$string['gcpmachinetype'] = 'GCP machine type';
$string['gcpmachinetypeex'] = 'Google Cloud Compute Engine machine type (e.g. n2d-custom-2-6144)';
$string['guacamoinstance_help'] = 'This is the content of the help tooltip associated with the guacamolename field. Markdown syntax is supported.';
$string['guacamole'] = 'Guacamole';
$string['guacamole:addinstance'] = 'Add a new guacamole';
$string['guacamole:configdaystodelete'] = 'Set number of days to delete a lab';
$string['guacamole:confignumberofinstances'] = 'Set number of instances of a lab';
$string['guacamole:configtimetoshutdown'] = 'Set minutes to shutdown a lab';
$string['guacamole:manageimages'] = 'Manage images';
$string['guacamole:submit'] = 'Submit guacamole';
$string['guacamole:view'] = 'View guacamole';
$string['guacamoleautherror'] = 'Could not connect to the virtual machine service. Please try again later or contact your administrator.';
$string['guacamolefieldset'] = 'Custom example fieldset';
$string['guacamoleimagename'] = 'Disk image name';
$string['guacamoleinstance'] = 'Lab name';
$string['guacamolename'] = 'Session name';
$string['guacamolename_help'] = 'This is the content of the help tooltip associated with the guacamolename field. Markdown syntax is supported.';
$string['help'] = 'Help';
$string['helpex'] = 'Help shown to the user';
$string['here'] = 'here';
$string['image'] = 'Image';
$string['imagedeleted'] = 'Image deleted';
$string['imagename'] = 'Image name';
$string['instruction'] = 'Click the button to acces';
$string['jsonfile'] = 'Google json file';
$string['labdesactivated'] = 'Lab desactivated';
$string['laststart'] = 'Last start';
$string['machinedesactivated'] = 'The machine is desactivated. Sorry for the inconvenience';
$string['machinenewbaseimage'] = 'This machine now has a new base image available, probably because we have updated the version of some program.';
$string['manageimages'] = 'Manage images';
$string['maxdaystodelete'] = "Max days to delete";
$string['maxtimetoshutdown'] = 'Max number of minutes to shutdown';
$string['mindaystodelete'] = "Min days to delete";
$string['mintimetoshutdown'] = 'Min number of minutes to shutdown';
$string['minutestoshutdown'] = 'Minutes to shutdown';
$string['mod'] = 'Modules';
$string['modulename'] = 'Guacamole';
$string['modulename_help'] = 'Use the guacamole module for virtual lab';
$string['modulenameplural'] = 'Guacamoles';
$string['noavailable'] = 'You can not create and start your machine now because we have reached the maximum allowed for machines like this. This is because there are other students who are now using them. Check back later to see if resources have already been released. Sorry for the disturbances.';
$string['noidcusername'] = 'This account has no Entra ID username, so the virtual machine cannot be opened.';
$string['notice'] = 'Notice';
$string['numberfreelab'] = 'Number of free laboratories: ';
$string['numberofinstances'] = 'Default max number of instances';
$string['ondeleting'] = 'You cannot start your machine because the machine is being deleted. Try again later';
$string['openinnewtab'] = 'The virtual machine is open in a new tab';
$string['openvirtualmachine'] = 'Open the virtual machine';
$string['outdatedbaseimage'] = 'Outdated base image';
$string['overviewcomputerstate'] = 'Computer state';
$string['overviewdeleting'] = 'Deleting';
$string['overviewimageinactive'] = 'Inactive';
$string['overviewloading'] = 'Loading';
$string['overviewnotstarted'] = 'Not started';
$string['overviewopendate'] = 'Open date';
$string['overviewrunning'] = 'Running';
$string['overviewstopped'] = 'Stopped';
$string['overviewstopping'] = 'Stopping';
$string['pluginadministration'] = 'Guacamole administration';
$string['pluginname'] = 'Guacamole';
$string['previousdisabled'] = 'The previous machine is disabled. Sorry for the inconvenience';
$string['privacy:metadata:google_cloud'] = 'In order to create a virtual lab, the Moodle user id is sent to Google Cloud Compute Engine as part of the instance and disk name.';
$string['privacy:metadata:google_cloud:instancename'] = 'The Compute Engine instance and disk name, which includes the Moodle user id.';
$string['privacy:metadata:google_cloud:userid'] = 'The Moodle user id included in the Google Cloud instance and disk name.';
$string['privacy:metadata:guacamole_computers'] = 'Information about the virtual lab computer assigned to a user.';
$string['privacy:metadata:guacamole_computers:cloudimage'] = 'The cloud disk image used to create the computer.';
$string['privacy:metadata:guacamole_computers:daystodelete'] = 'The number of days after which the computer is deleted.';
$string['privacy:metadata:guacamole_computers:guaidconnection'] = 'The Guacamole connection identifier for the computer.';
$string['privacy:metadata:guacamole_computers:imageid'] = 'The disk image used by the computer.';
$string['privacy:metadata:guacamole_computers:minutestoshutdown'] = 'The number of idle minutes after which the computer is stopped.';
$string['privacy:metadata:guacamole_computers:root'] = 'The Moodle site address associated with the computer.';
$string['privacy:metadata:guacamole_computers:state'] = 'The current state of the computer.';
$string['privacy:metadata:guacamole_computers:timecreated'] = 'The time when the computer was created.';
$string['privacy:metadata:guacamole_computers:timelaststart'] = 'The time when the computer was last started.';
$string['privacy:metadata:guacamole_computers:timelaststop'] = 'The time when the computer was last stopped.';
$string['privacy:metadata:guacamole_computers:timetodelete'] = 'The time when the computer is scheduled to be deleted.';
$string['privacy:metadata:guacamole_computers:userid'] = 'The user who owns the computer.';
$string['privacy:metadata:guacamole_server'] = 'In order to open a virtual lab, a user identifier is sent to the Apache Guacamole server so that a matching Guacamole account can be created and granted access to the connection.';
$string['privacy:metadata:guacamole_server:username'] = 'The Guacamole account name: the Moodle username, or the Entra ID / OpenID Connect username from auth_oidc when that source is configured.';
$string['privacy:path:computer'] = 'Computer {$a}';
$string['privacy:path:computers'] = 'Guacamole computers';
$string['projectcloud'] = 'Cloud project';
$string['projectcloudex'] = 'Project name at cloud';
$string['proyectcloudzone'] = 'Zone cloud project';
$string['prueba'] = 'Prueba';
$string['redirectedfewminutes'] = 'It will be redirected approximately in a few minutes';
$string['secondswait'] = 'Seconds wait';
$string['secondswaitex'] = 'Number of seconds that delays the start of a laboratory';
$string['showimages'] = 'Show images';
$string['sourceimage'] = 'Source image url from cloud';
$string['start'] = 'Start virtual machine';
$string['starting'] = 'Please wait. The lab is starting';
$string['startvirtualmachine'] = 'Start the virtual machine';
$string['state'] = 'State';
$string['stophour'] = 'Stop hour';
$string['templatesgroup'] = 'Templates group';
$string['templatesgroupex'] = 'Group where are the templates';
$string['timeremainingdelete'] = 'Time remaining before deletion';
$string['timeremainingshutdown'] = 'Time remaining before automatic shutdown';
$string['trylater'] = 'You cannot start your machine. Please refresh the previous tab and try again later';
$string['username'] = 'Guacamole user name';
$string['usernamesource'] = 'Guacamole username source';
$string['usernamesource_desc'] = 'Choose which identifier is used as the Guacamole account name for each Moodle user. Moodle username keeps the current behaviour. Entra ID uses the OpenID Connect username stored by the auth_oidc plugin.';
$string['usernamesourceoidc'] = 'Entra ID / OpenID Connect username (auth_oidc)';
$string['usernamesourceusername'] = 'Moodle username';
$string['userpass'] = 'Guacamole user pass';
$string['viewcreating'] = 'Your virtual machine is being created and started. This page will refresh automatically once it is ready.';
$string['viewloading'] = 'Your virtual machine is starting. This page will refresh automatically once it is ready.';
$string['viewshutdown'] = 'Your virtual machine is shutting down. Please try again in a few moments.';


$string['vm_creating']   = 'Creating virtual machine (this may take a few minutes)…';
$string['vm_creationinprogress'] = 'Virtual machine creation is already in progress. Please wait…';
$string['vm_preparing'] = 'Preparing environment…';
$string['vm_ready']     = 'Validating remote desktop service…';
$string['vm_restarting'] = 'Restarting virtual machine…';
$string['vm_running']   = 'Connecting to virtual desktop…';
$string['vm_staging']   = 'Starting virtual machine…';
$string['vm_startfailed'] = 'The virtual machine failed to start (GCP status: {$a}). Please try again later or contact your administrator.';
$string['vm_starttimeout'] = 'The virtual machine did not reach the running state in time (last GCP status: {$a}). Please try again later.';
$string['vm_title']          = 'Starting virtual machine';
$string['youcandeleteifyouwish'] = 'If you wish you can delete the current machine that you have created and start a new one from the new image, but keep in mind that everything that is not saved in the disk drive "Guacamole" will be lost.';
