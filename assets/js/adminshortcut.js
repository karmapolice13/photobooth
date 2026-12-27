/* globals photoboothTools staffPanel */
/* exported adminsettings */
let admincount = 0;

function countreset() {
    admincount = 0;
}

// eslint-disable-next-line no-unused-vars
function adminsettings(rootPath = '') {
    if (admincount == 5) {
        if (config.staff_panel) {
            countreset();
            staffPanel.open();

            return;
        }
        photoboothTools.navigate(rootPath + 'login');
    }
    photoboothTools.console.log(admincount);
    admincount++;
    setTimeout(countreset, 5000);
}
