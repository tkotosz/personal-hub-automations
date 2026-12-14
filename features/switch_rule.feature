Feature: Turn a rule on or off
  In order to stop a rule for a while without losing it
  As the owner
  I want to turn rules off and on again

  Rules:
    - A rule that is off does not start on its trigger; its runs not finished are cancelled.
    - Turning a rule on clears the pause of a rule that turned itself off.

  Background:
    Given the services publish "activities.activity.*"
    And the owner has the rule "Later":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - delay: 2d
        - notify: { title: Two days later }
      """

  Scenario: Off cancels the waiting runs
    Given the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When the owner turns "Later" off
    Then the run is cancelled
    And the run ended: "Its rule was turned off."
    When 2 days pass
    Then the owner is not notified

  Scenario: On again clears a pause
    Given the rule "Later" paused itself
    When the owner turns "Later" on
    Then the rule "Later" is on, not paused
