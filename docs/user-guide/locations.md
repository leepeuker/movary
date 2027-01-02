# Locations

Locations let you record where you watched each play, such as at home, at a friend's house, or at a cinema. Each account maintains its own list of locations.

## Manage locations

Open **Settings → Account → Locations**. If locations are disabled, select **Enable locations** before managing the list.

To add a location:

1. Select **Add location**.
2. Enter a name.
3. Select **Cinema** when the location is a movie theater.
4. Select **Public** to share the location with people who can see your movie activity. Open the help next to the checkbox for details.
5. Select **Create**.

The locations table shows whether each location is a cinema, whether it is public, and how many plays are assigned to it. Select a row to edit or delete the location.

Marking a location as a cinema makes its plays available to the **Last Plays Cinema** dashboard row. Deleting a location preserves the associated watch entries but removes their location assignment.

## Assign a location to a play

Choose a location from the location field when adding a play. To change the location later, open the movie page, select **View all** under the play count, and select the play you want to edit.

Locations belong to individual play entries. If you watch the same movie at different places or on different dates, each entry can use a different location.

The settings button beside the location field opens the location-management page when you need to add or edit an option.

## Location visibility

Locations are private by default. Your [account privacy setting](privacy-and-sharing.md) controls who can see your movie activity.

| Locations | Public checkbox | Who can see the location |
|:----------|:----------------|:-------------------------|
| Enabled | Off | Only you |
| Enabled | On | You and anyone your account privacy setting allows to see your movie activity |
| Disabled | Either | Hidden on pages and in API reads, including your own |

These rules apply to location details on plays and to the **Movies** location filter. The **Top Locations** dashboard row counts plays at locations the viewer can see. The **Last Plays Cinema** row includes plays at visible locations marked as cinemas. You can also hide either row in your [dashboard settings](dashboard-and-statistics.md#customize-the-dashboard).

Plays at hidden locations are still included in regular history and play totals for people who can see your movie activity.

## Disable locations

Select **Disable locations** under **Settings → Account → Locations** to hide locations and their controls. Movary keeps your locations, sharing choices, and play assignments, including when you edit a play while locations are disabled. They return when you enable locations again.

Your [personal history CSV export](personal-data.md#export-csv-files) includes saved locations so you can keep a complete copy of your history.

## API access

With a personal API token, clients can list and read visible locations under `/api/v1/users/<username>/locations`. A hidden location is omitted from the list and returns `404` on a direct lookup for a caller who can read the account's movie data. A visible play with a hidden location returns `locationId: null`.

Only the account owner can manage locations or assign them to plays.
