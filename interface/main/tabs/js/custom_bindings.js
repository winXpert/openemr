/**
 * custom_bindings.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2016 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2016 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

ko.bindingHandlers.location={
    init: function(element,valueAccessor, allBindings,viewModel, bindingContext)
    {
        var tabData = ko.unwrap(valueAccessor());
        tabData.window=element.contentWindow;
        element.addEventListener("load",
            function()
            {

                var cwDocument;
                try {
                    cwDocument=this.contentWindow.document;
                } catch ( e ) {
                    // The document is not available, possibly because it's on another domain (ie NewCrop)
                    cwDocument = false;
                }

                var titleText = xl("Unknown");
                try {
                    if (cwDocument) {
                        var documentTitle = cwDocument.title || "";
                        var titleElement = cwDocument.querySelector(".title, b, title");
                        if (!documentTitle && titleElement) {
                            documentTitle = titleElement.textContent || "";
                        }
                        if (documentTitle.trim()) {
                            titleText = documentTitle.trim();
                        }
                    } else {
                        // Cross-origin pages, such as eRx, cannot expose their document.
                        var currentUrl = tabData.url?.() ?? '';
                        var erxMarkers = ['/interface/eRx.php', 'newcrop'];
                        var isErxPage = currentUrl && erxMarkers.some(function (marker) {
                            return currentUrl.includes(marker);
                        });
                        titleText = xl(isErxPage ? 'Ensora eRx' : 'Unknown');
                    }
                } catch (e) {
                    // A title/DOM error must not leave the tab stuck on Loading.
                    titleText = xl("Unknown");
                }
                tabData.title(titleText);
            } ,true
        );

    },
    update: function(element,valueAccessor, allBindings,viewModel, bindingContext)
    {
        var tabData = ko.unwrap(valueAccessor());
        element.src=tabData.url();
    }
};

ko.bindingHandlers.iframeName = {
    init: function(element,valueAccessor, allBindings,viewModel, bindingContext)
    {
    },
    update: function(element,valueAccessor, allBindings,viewModel, bindingContext)
    {
        element.name=ko.unwrap(valueAccessor());
    }
};
